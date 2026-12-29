<?php

use App\Ai\Agents\BookmarkAssistant;
use App\Models\Bookmark;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Responses\Data\ToolCall;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
});

/** Posts a question asking for server-sent events. */
function askStream(array $data)
{
    return test()->actingAs(test()->user)->postJson('/api/ask', $data, ['Accept' => 'text/event-stream']);
}

/**
 * The events of a server-sent event body, as [name, decoded data] pairs.
 *
 * @return list<array{0: string, 1: array<string, mixed>}>
 */
function events(string $body): array
{
    preg_match_all('/^event: (.+)\ndata: (.+)$/m', $body, $matches, PREG_SET_ORDER);

    return array_map(fn (array $m) => [$m[1], json_decode($m[2], true)], $matches);
}

test('the answer streams as deltas and ends with the whole answer and its sources', function () {
    $octane = Bookmark::factory()->for($this->user)->create(['title' => 'Octane', 'url' => 'https://laravel.com/docs/octane']);
    BookmarkAssistant::fake(["Octane은 [#{$octane->id}]에 있어요."]);

    $response = askStream(['question' => 'Octane 글?'])->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('text/event-stream');

    $events = events($response->streamedContent());
    $deltas = array_filter($events, fn ($e) => $e[0] === 'delta');
    expect(implode('', array_map(fn ($e) => $e[1]['text'], $deltas)))->toBe("Octane은 [#{$octane->id}]에 있어요.")
        ->and(count($deltas))->toBeGreaterThan(1);

    [$name, $done] = end($events);
    expect($name)->toBe('done')
        ->and($done['answer'])->toBe("Octane은 [#{$octane->id}]에 있어요.")
        ->and($done['sources'])->toBe([['id' => $octane->id, 'title' => 'Octane', 'url' => 'https://laravel.com/docs/octane']])
        ->and(Conversation::find($done['conversation_id'])?->participant->is($this->user))->toBeTrue();
});

test('a search shows up as a tool event before the answer', function () {
    BookmarkAssistant::fake([
        new ToolCall('call_1', 'SearchBookmarks', ['query' => 'octane']),
        '없어요.',
    ]);

    $events = events(askStream(['question' => 'Octane 글?'])->streamedContent());

    $names = array_column($events, 0);
    expect($events[0])->toBe(['tool', ['name' => 'SearchBookmarks']])
        ->and(end($names))->toBe('done')
        ->and(end($events)[1]['answer'])->toBe('없어요.');
});

test('a streamed answer continues the conversation like a plain one', function () {
    BookmarkAssistant::fake(['첫 답.', '둘째 답.']);

    $first = collect(events(askStream(['question' => '하나'])->streamedContent()))->last()[1]['conversation_id'];
    $second = collect(events(askStream(['question' => '둘', 'conversation_id' => $first])->streamedContent()))->last()[1]['conversation_id'];

    expect($second)->toBe($first)
        ->and(Conversation::findOrFail($first)->messages()->count())->toBe(4);
});

test('a model failure while streaming ends with an error event', function () {
    BookmarkAssistant::fake(fn () => throw new ConnectionException('down'));

    $events = events(askStream(['question' => 'hi'])->assertOk()->streamedContent());

    expect(end($events))->toBe(['error', ['message' => 'AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요']]);
});

test('an empty streamed answer ends with an error event', function () {
    BookmarkAssistant::fake(['   ']);

    $events = events(askStream(['question' => 'hi'])->streamedContent());

    expect(end($events))->toBe(['error', ['message' => 'AI가 답을 마무리하지 못했습니다. 질문을 바꿔 다시 시도해주세요']]);
});

test('bad input and someone else\'s conversation are refused before the stream starts', function () {
    BookmarkAssistant::fake();

    askStream([])->assertStatus(422)->assertJsonValidationErrors('question');
    askStream(['question' => 'hi', 'conversation_id' => '0195f2a0-0000-7000-8000-000000000000'])->assertNotFound();

    BookmarkAssistant::assertNeverPrompted();
});
