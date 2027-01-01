<?php

use App\Ai\Agents\BookmarkAssistant;
use App\Ai\Tools\ListTags;
use App\Ai\Tools\SearchBookmarks;
use App\Models\Bookmark;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Ai\Tools\Request as ToolRequest;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->other = User::factory()->create();
});

function bookmarkFor(User $user, array $attributes = [], array $tags = []): Bookmark
{
    $bookmark = Bookmark::factory()->for($user)->create($attributes);
    foreach ($tags as $name) {
        $bookmark->tags()->attach($user->tags()->firstOrCreate(['name' => $name]));
    }

    return $bookmark;
}

function search(User $user, array $arguments): string
{
    return (string) (new SearchBookmarks($user))->handle(new ToolRequest($arguments));
}

// The tools

test('search finds the user\'s bookmarks by keyword in the title, summary or url', function () {
    $byTitle = bookmarkFor($this->user, ['title' => 'Octane worker mode']);
    $bySummary = bookmarkFor($this->user, ['title' => 'A post', 'summary' => 'FrankenPHP keeps workers warm.']);
    bookmarkFor($this->user, ['title' => 'Gardening', 'url' => 'https://plants.example/']);

    // The collection engine matches the query as one phrase; Meilisearch also matches single
    // words and meaning (HybridSearchTest checks what the tool sends it).
    expect(search($this->user, ['query' => 'octane']))->toContain("[#{$byTitle->id}] Octane worker mode")
        ->not->toContain('Gardening')
        ->and(search($this->user, ['query' => 'frankenphp']))->toContain("[#{$bySummary->id}] A post")
        ->toContain('About: FrankenPHP keeps workers warm.');
});

test('search never returns another user\'s bookmarks', function () {
    bookmarkFor($this->other, ['title' => 'Octane secrets'], ['octane']);

    expect(search($this->user, ['query' => 'octane']))->toBe('No bookmarks matched.')
        ->and(search($this->user, ['query' => '', 'tag' => 'octane']))->toBe('No bookmarks matched.');
});

test('search filters by tag and treats LIKE wildcards as text', function () {
    $tagged = bookmarkFor($this->user, ['title' => 'Queues'], ['php']);
    bookmarkFor($this->user, ['title' => 'Queues in Go'], ['go']);
    bookmarkFor($this->user, ['title' => 'Anything']);

    expect(search($this->user, ['query' => '', 'tag' => ' PHP ']))->toContain("[#{$tagged->id}]")
        ->not->toContain('Queues in Go')
        ->and(search($this->user, ['query' => '%%']))->toBe('No bookmarks matched.');
});

test('a tag name is a filter, not a keyword: the index holds no tags', function () {
    $bread = bookmarkFor($this->user, ['title' => 'Sourdough basics'], ['baking']);

    expect(search($this->user, ['query' => 'baking']))->toBe('No bookmarks matched.')
        ->and(search($this->user, ['query' => '', 'tag' => 'baking']))->toContain("[#{$bread->id}]");
});

test('a one-letter keyword still searches, so a Korean word like 빵 works', function () {
    $bread = bookmarkFor($this->user, ['title' => '빵 굽기']);
    bookmarkFor($this->user, ['title' => 'Octane']);

    expect(search($this->user, ['query' => '빵']))->toContain("[#{$bread->id}]")->not->toContain('Octane');
});

test('search returns at most eight bookmarks', function () {
    foreach (range(1, 10) as $i) {
        bookmarkFor($this->user, ['title' => "Laravel tip {$i}"]);
    }

    expect(substr_count(search($this->user, ['query' => 'laravel']), '[#'))->toBe(SearchBookmarks::LIMIT);
});

test('list tags shows only the user\'s tags with counts', function () {
    bookmarkFor($this->user, [], ['php', 'octane']);
    bookmarkFor($this->user, [], ['php']);
    bookmarkFor($this->other, [], ['secret']);

    expect((string) (new ListTags($this->user))->handle(new ToolRequest([])))->toBe('php (2), octane (1)')
        ->and((string) (new ListTags(User::factory()->create()))->handle(new ToolRequest([])))->toBe('The user has no tags yet.');
});

test('the assistant gets tools bound to the signed-in user', function () {
    BookmarkAssistant::fake(['없어요.']);

    $this->actingAs($this->user)->postJson('/api/ask', ['question' => 'Octane 글 있어?'])->assertOk();

    BookmarkAssistant::assertPrompted(function ($prompt) {
        $tools = iterator_to_array($prompt->agent->tools());
        $search = (fn () => $this->user)->call($tools[0]);

        return $prompt->prompt === 'Octane 글 있어?' && $search->is($this->user);
    });
});

// The endpoint

test('the answer comes back with the cited bookmarks as sources', function () {
    $octane = bookmarkFor($this->user, ['title' => 'Octane', 'url' => 'https://laravel.com/docs/octane']);
    $queues = bookmarkFor($this->user, ['title' => 'Queues', 'url' => 'https://laravel.com/docs/queues']);
    BookmarkAssistant::fake(["Octane은 [#{$octane->id}]에, 큐는 [#{$queues->id}]와 [#{$octane->id}]에 있어요."]);

    $this->actingAs($this->user)->postJson('/api/ask', ['question' => '워커 관련 글?'])
        ->assertOk()
        ->assertJson([
            'answer' => "Octane은 [#{$octane->id}]에, 큐는 [#{$queues->id}]와 [#{$octane->id}]에 있어요.",
            'sources' => [
                ['id' => $octane->id, 'title' => 'Octane', 'url' => 'https://laravel.com/docs/octane'],
                ['id' => $queues->id, 'title' => 'Queues', 'url' => 'https://laravel.com/docs/queues'],
            ],
        ])
        ->assertJsonCount(2, 'sources');
});

test('an id that is not the user\'s bookmark never becomes a source', function () {
    $theirs = bookmarkFor($this->other, ['title' => 'Private']);
    BookmarkAssistant::fake(["[#{$theirs->id}] 그리고 [#999999]"]);

    $this->actingAs($this->user)->postJson('/api/ask', ['question' => '아무거나'])
        ->assertOk()
        ->assertJsonPath('sources', [])
        ->assertDontSee('Private');
});

test('a question is required and kept short', function () {
    BookmarkAssistant::fake();

    $this->actingAs($this->user)->postJson('/api/ask', [])->assertJsonValidationErrors('question');
    $this->actingAs($this->user)->postJson('/api/ask', ['question' => str_repeat('a', 501)])
        ->assertJsonValidationErrors('question');

    BookmarkAssistant::assertNeverPrompted();
});

test('guests cannot ask', function () {
    BookmarkAssistant::fake();

    $this->postJson('/api/ask', ['question' => 'hi'])->assertUnauthorized();

    BookmarkAssistant::assertNeverPrompted();
});

test('a model failure is a 502', function () {
    BookmarkAssistant::fake(fn () => throw new ConnectionException('down'));

    $this->actingAs($this->user)->postJson('/api/ask', ['question' => 'hi'])
        ->assertStatus(502)
        ->assertJsonPath('message', 'AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요');
});

test('an empty answer is a 502', function () {
    BookmarkAssistant::fake(['  ']);

    $this->actingAs($this->user)->postJson('/api/ask', ['question' => 'hi'])
        ->assertStatus(502)
        ->assertJsonPath('message', 'AI가 답을 마무리하지 못했습니다. 질문을 바꿔 다시 시도해주세요');
});

test('asking is limited to ten questions a minute', function () {
    BookmarkAssistant::fake(fn () => '없어요.');
    RateLimiter::clear('asks');

    foreach (range(1, 10) as $i) {
        $this->actingAs($this->user)->postJson('/api/ask', ['question' => "q{$i}"])->assertOk();
    }

    $this->actingAs($this->user)->postJson('/api/ask', ['question' => 'q11'])->assertTooManyRequests();
});
