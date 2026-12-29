<?php

use App\Ai\Agents\BookmarkAssistant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Models\Conversation;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->other = User::factory()->create();
});

/** What the model was sent before the new question, as "role: text" lines. */
function history(iterable $messages): array
{
    return collect($messages)
        ->map(fn (Message $m) => $m->role->value.': '.$m->content)
        ->values()
        ->all();
}

test('a first question starts a conversation the user owns', function () {
    BookmarkAssistant::fake(['아직 없어요.']);

    $id = $this->actingAs($this->user)->postJson('/api/ask', ['question' => 'Octane 글 있어?'])
        ->assertOk()
        ->json('conversation_id');

    $conversation = Conversation::findOrFail($id);
    expect($conversation->participant->is($this->user))->toBeTrue()
        ->and($conversation->title)->toBe('Octane 글 있어?')
        ->and($conversation->messages()->pluck('role')->all())->toBe(['user', 'assistant']);
});

test('a follow-up question continues the same conversation with the earlier turns', function () {
    BookmarkAssistant::fake(['Octane [#1]과 Queues [#2]가 있어요.', '두 번째는 Queues [#2]예요.']);

    $id = $this->actingAs($this->user)->postJson('/api/ask', ['question' => '워커 글?'])->json('conversation_id');
    $assistant = (new BookmarkAssistant($this->user))->continue($id, as: $this->user);
    expect(history($assistant->messages()))->toBe(['user: 워커 글?', 'assistant: Octane [#1]과 Queues [#2]가 있어요.']);

    $this->actingAs($this->user)->postJson('/api/ask', ['question' => '두 번째 거 다시', 'conversation_id' => $id])
        ->assertOk()
        ->assertJsonPath('conversation_id', $id)
        ->assertJsonPath('answer', '두 번째는 Queues [#2]예요.');

    expect(Conversation::count())->toBe(1)
        ->and(history($assistant->messages()))->toHaveCount(4);
});

test('without a conversation_id every question starts over', function () {
    BookmarkAssistant::fake(['하나', '둘']);

    $first = $this->actingAs($this->user)->postJson('/api/ask', ['question' => 'a'])->json('conversation_id');
    $second = $this->actingAs($this->user)->postJson('/api/ask', ['question' => 'b'])->json('conversation_id');

    expect($first)->not->toBe($second)
        ->and(Conversation::count())->toBe(2);
});

test('another user\'s conversation cannot be continued or read', function () {
    BookmarkAssistant::fake(['비밀 북마크는 [#7]이에요.', '없어요.']);
    $theirs = $this->actingAs($this->other)->postJson('/api/ask', ['question' => '비밀 글?'])->json('conversation_id');

    $this->actingAs($this->user)->postJson('/api/ask', ['question' => '방금 뭐라고 했지?', 'conversation_id' => $theirs])
        ->assertNotFound()
        ->assertJsonPath('message', '대화를 찾을 수 없습니다. 새 대화로 다시 물어봐주세요');

    BookmarkAssistant::assertPrompted(fn ($prompt) => $prompt->prompt === '비밀 글?');
    BookmarkAssistant::assertNotPrompted(fn ($prompt) => $prompt->prompt === '방금 뭐라고 했지?');
    expect(Conversation::findOrFail($theirs)->messages()->count())->toBe(2);
});

test('an unknown or malformed conversation_id is refused', function () {
    BookmarkAssistant::fake();

    $this->actingAs($this->user)
        ->postJson('/api/ask', ['question' => 'hi', 'conversation_id' => '0195f2a0-0000-7000-8000-000000000000'])
        ->assertNotFound();
    $this->actingAs($this->user)->postJson('/api/ask', ['question' => 'hi', 'conversation_id' => 'nope'])
        ->assertJsonValidationErrors('conversation_id');

    BookmarkAssistant::assertNeverPrompted();
});

test('only the latest messages are sent back to the model', function () {
    BookmarkAssistant::fake(fn () => '네.');
    $this->withoutMiddleware(ThrottleRequests::class);

    $id = null;
    foreach (range(1, 11) as $i) {
        $id = $this->actingAs($this->user)
            ->postJson('/api/ask', array_filter(['question' => "q{$i}", 'conversation_id' => $id]))
            ->json('conversation_id');
    }

    // Eleven turns are 22 stored messages; the next question goes out with the latest 20.
    $sent = history((new BookmarkAssistant($this->user))->continue($id, as: $this->user)->messages());
    expect(Conversation::findOrFail($id)->messages()->count())->toBe(22)
        ->and($sent)->toHaveCount(BookmarkAssistant::HISTORY)
        ->and($sent[0])->toBe('user: q2');
});
