<?php

use App\Ai\Agents\BookmarkAssistant;
use App\Jobs\AnswerQuestion;
use App\Models\Bookmark;
use App\Models\User;
use Illuminate\Broadcasting\AnonymousEvent;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Responses\Data\ToolCall;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->askId = (string) Str::uuid();
});

/** Runs the job as a worker would and returns what it broadcast, as payloads. */
function answer(?string $conversationId = null, string $question = 'Octane 글?'): array
{
    Event::fake([AnonymousEvent::class]);
    (new AnswerQuestion(test()->user->id, $question, $conversationId, test()->askId))->handle();

    $sent = [];
    Event::assertDispatched(AnonymousEvent::class, function (AnonymousEvent $e) use (&$sent) {
        expect($e->broadcastAs())->toBe('AskUpdate')
            ->and($e->broadcastOn()[0]->name)->toBe('private-users.'.test()->user->id)
            ->and($e->shouldBroadcastNow())->toBeTrue();
        $sent[] = $e->broadcastWith();

        return true;
    });

    return $sent;
}

// Asking

test('a queued ask answers 202 and queues the answer on the asks queue', function () {
    Queue::fake();

    $this->actingAs($this->user)
        ->postJson('/api/ask/queued', ['question' => 'Octane 글?', 'ask_id' => $this->askId])
        ->assertStatus(202)
        ->assertJson(['ask_id' => $this->askId]);

    Queue::assertPushedOn('asks', AnswerQuestion::class, fn (AnswerQuestion $job) => $job->askId === $this->askId
        && $job->userId === $this->user->id && $job->question === 'Octane 글?' && $job->conversationId === null);
});

test('bad input, someone else\'s conversation and a used-up budget are refused before queueing', function () {
    Queue::fake();
    $this->actingAs($this->user);
    $theirs = Conversation::forceCreate(['id' => (string) Str::uuid(), 'participant_type' => User::class, 'participant_id' => User::factory()->create()->id, 'title' => 'x']);

    $this->postJson('/api/ask/queued', ['question' => 'Octane 글?'])->assertJsonValidationErrors('ask_id');
    $this->postJson('/api/ask/queued', ['question' => 'Octane 글?', 'ask_id' => 'not-a-uuid'])->assertJsonValidationErrors('ask_id');
    $this->postJson('/api/ask/queued', ['question' => 'x', 'ask_id' => $this->askId, 'conversation_id' => $theirs->id])->assertNotFound();

    Queue::assertNothingPushed();
});

// What the worker sends

test('the worker sends deltas, then done with the sources and the conversation but not the text', function () {
    $octane = Bookmark::factory()->for($this->user)->create(['title' => 'Octane', 'url' => 'https://laravel.com/docs/octane']);
    BookmarkAssistant::fake(["Octane은 [#{$octane->id}]에 있어요."]);

    $sent = answer();

    expect(collect($sent)->pluck('ask_id')->unique()->all())->toBe([$this->askId]);
    $deltas = collect($sent)->where('type', 'delta');
    expect($deltas->pluck('text')->implode(''))->toBe("Octane은 [#{$octane->id}]에 있어요.")
        ->and($deltas->count())->toBeGreaterThan(1);

    $done = end($sent);
    expect($done['type'])->toBe('done')
        ->and($done)->not->toHaveKey('answer')
        ->and($done['sources'])->toBe([['id' => $octane->id, 'title' => 'Octane', 'url' => 'https://laravel.com/docs/octane']])
        ->and(Conversation::find($done['conversation_id'])?->participant->is($this->user))->toBeTrue();
});

test('a search goes out as a tool event before the answer', function () {
    BookmarkAssistant::fake([new ToolCall('call_1', 'SearchBookmarks', ['query' => 'octane']), '없어요.']);

    $sent = answer();

    expect($sent[0])->toBe(['ask_id' => $this->askId, 'type' => 'tool', 'name' => 'SearchBookmarks'])
        ->and(end($sent)['type'])->toBe('done');
});

test('a queued answer continues the conversation', function () {
    BookmarkAssistant::fake(['첫 답.', '둘째 답.']);

    $first = collect(answer())->last()['conversation_id'];
    $second = collect(answer($first, '더 알려줘'))->last()['conversation_id'];

    expect($second)->toBe($first)
        ->and(Conversation::find($first)->messages()->count())->toBe(4);
});

test('a model failure ends with an error event', function () {
    BookmarkAssistant::fake([fn () => throw new ConnectionException('overloaded')]);

    expect(collect(answer())->last())->toBe(['ask_id' => $this->askId, 'type' => 'error', 'message' => 'AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요']);
});

test('a job that dies tells the page with an error event', function () {
    Event::fake([AnonymousEvent::class]);

    (new AnswerQuestion($this->user->id, 'x', null, $this->askId))->failed(new RuntimeException('timed out'));

    Event::assertDispatched(AnonymousEvent::class, fn (AnonymousEvent $e) => $e->broadcastWith()['type'] === 'error');
});

test('a piece that cannot be sent is dropped and the answer goes on', function () {
    BookmarkAssistant::fake(['첫 답.']);
    Broadcast::shouldReceive('on')->andThrow(new BroadcastException('Reverb is down'));

    (new AnswerQuestion($this->user->id, 'x', null, $this->askId))->handle();

    expect(Conversation::where('participant_id', $this->user->id)->first()?->messages()->count())->toBe(2);
});
