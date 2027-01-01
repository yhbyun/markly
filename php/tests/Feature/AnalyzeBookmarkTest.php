<?php

use App\Ai\Agents\BookmarkSummarizer;
use App\Ai\Agents\TagSuggester;
use App\Jobs\AnalyzeBookmark;
use App\Models\Bookmark;
use App\Models\User;
use App\Services\PageText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->bookmark = Bookmark::factory()->for($this->user)->create([
        'url' => 'https://example.com/post',
        'title' => 'Octane 소개',
        'ai_status' => 'pending',
    ]);
    Http::fake(['example.com/*' => Http::response(
        '<main><p>Octane keeps the app in memory.</p><script>steal()</script></main>', 200, ['Content-Type' => 'text/html'],
    )]);
});

/** Runs the job the way a queue worker would, for the bookmark's current URL unless told otherwise. */
function analyze(Bookmark $bookmark, ?string $url = null): void
{
    (new AnalyzeBookmark($bookmark->id, $url ?? $bookmark->url))->handle(app(PageText::class));
}

/** Gives the user a tag on a fresh bookmark of theirs, so it counts as an existing tag. */
function tagUsedElsewhere(User $user, string $name): void
{
    $tag = $user->tags()->firstOrCreate(['name' => $name]);
    Bookmark::factory()->for($user)->create()->tags()->attach($tag);
}

// The job

test('the job stores a summary and cleaned tag suggestions', function () {
    tagUsedElsewhere($this->user, 'php');
    $this->bookmark->tags()->attach($this->user->tags()->firstOrCreate(['name' => 'laravel']));
    BookmarkSummarizer::fake(['Octane은 앱을 메모리에 올려 두고 요청을 처리한다.']);
    TagSuggester::fake([['tags' => [' PHP ', 'Laravel', 'octane', 'workers', 'memory']]]);

    analyze($this->bookmark);

    BookmarkSummarizer::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, "<page>\nOctane keeps the app in memory.\n</page>")
        && ! str_contains($prompt->prompt, 'steal()'));
    TagSuggester::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, "The user's existing tags: laravel, php")
        && str_contains($prompt->prompt, 'Tags already on this bookmark: laravel'));

    $fresh = $this->bookmark->fresh();
    expect($fresh->summary)->toBe('Octane은 앱을 메모리에 올려 두고 요청을 처리한다.')
        ->and($fresh->suggested_tags)->toBe(['php', 'octane', 'workers'])
        ->and($fresh->ai_status)->toBe('ready')
        ->and($fresh->summarized_at)->not->toBeNull();
});

test('a job for an old url does nothing', function () {
    BookmarkSummarizer::fake();
    TagSuggester::fake();

    analyze($this->bookmark, 'https://example.com/old');

    BookmarkSummarizer::assertNeverPrompted();
    expect($this->bookmark->fresh()->ai_status)->toBe('pending');
});

test('a page that cannot be read fails without calling the models', function (string $url) {
    Http::fake(['example.org/*' => fn () => throw new ConnectionException('down')]);
    $this->bookmark->forceFill(['url' => $url])->save();
    BookmarkSummarizer::fake();
    TagSuggester::fake();

    analyze($this->bookmark);

    BookmarkSummarizer::assertNeverPrompted();
    TagSuggester::assertNeverPrompted();
    expect($this->bookmark->fresh()->ai_status)->toBe('failed');
})->with([
    'unreachable' => 'https://example.org/down',
    'internal address' => 'http://169.254.169.254/latest/meta-data/',
]);

test('a page without text fails without calling the models', function () {
    Http::fake(['example.net/*' => Http::response('<body><script>x()</script></body>', 200, ['Content-Type' => 'text/html'])]);
    $this->bookmark->forceFill(['url' => 'https://example.net/empty'])->save();
    BookmarkSummarizer::fake();

    analyze($this->bookmark);

    BookmarkSummarizer::assertNeverPrompted();
    expect($this->bookmark->fresh()->ai_status)->toBe('failed');
});

test('a model error is thrown so the queue tries again, and the last failure marks the bookmark', function () {
    BookmarkSummarizer::fake([fn () => throw new ConnectionException('overloaded')]);

    expect(fn () => analyze($this->bookmark))->toThrow(ConnectionException::class);
    expect($this->bookmark->fresh()->ai_status)->toBe('pending');

    (new AnalyzeBookmark($this->bookmark->id, $this->bookmark->url))->failed(new ConnectionException('overloaded'));
    expect($this->bookmark->fresh()->ai_status)->toBe('failed');
});

test('the job retries twice with a growing wait', function () {
    $job = new AnalyzeBookmark(1, 'https://example.com');

    expect($job->tries)->toBe(3)->and($job->backoff())->toBe([10, 30]);
});

// Queuing it

test('a new bookmark queues an analysis of its url', function () {
    Queue::fake();

    $this->postJson('/api/bookmarks', ['url' => 'https://example.com/a', 'title' => 'A'])
        ->assertJsonPath('aiStatus', 'pending');

    Queue::assertPushed(AnalyzeBookmark::class, fn ($job) => $job->url === 'https://example.com/a');
});

test('a changed url clears the old results and queues a new analysis', function () {
    Queue::fake();
    $this->bookmark->forceFill(['summary' => '예전 요약', 'summarized_at' => now(), 'suggested_tags' => ['old']])->save();

    $this->patchJson("/api/bookmarks/{$this->bookmark->id}", ['title' => 'Renamed']);
    Queue::assertNotPushed(AnalyzeBookmark::class);

    $this->patchJson("/api/bookmarks/{$this->bookmark->id}", ['url' => 'https://example.org/other'])
        ->assertOk()
        ->assertJsonPath('summary', null)
        ->assertJsonPath('suggestedTags', [])
        ->assertJsonPath('aiStatus', 'pending');
    Queue::assertPushed(AnalyzeBookmark::class, fn ($job) => $job->url === 'https://example.org/other');
});

test('analyze again answers 202 and keeps the old summary until the new one arrives', function () {
    Queue::fake();
    $this->bookmark->forceFill(['summary' => '예전 요약', 'ai_status' => 'ready'])->save();

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/analysis")
        ->assertStatus(202)
        ->assertJsonPath('aiStatus', 'pending')
        ->assertJsonPath('summary', '예전 요약');

    Queue::assertPushed(AnalyzeBookmark::class);
});

test('pressing analyze twice queues one job', function () {
    Queue::fake();

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/analysis")->assertStatus(202);
    $this->postJson("/api/bookmarks/{$this->bookmark->id}/analysis")->assertStatus(202);

    Queue::assertPushed(AnalyzeBookmark::class, 1);
});

test('a job for a new url is queued while the old one waits', function () {
    Queue::fake();

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/analysis")->assertStatus(202);
    $this->patchJson("/api/bookmarks/{$this->bookmark->id}", ['url' => 'https://example.com/other'])->assertOk();

    Queue::assertPushed(AnalyzeBookmark::class, 2);
    Queue::assertPushed(AnalyzeBookmark::class, fn (AnalyzeBookmark $job) => $job->url === 'https://example.com/other');
});

test('once the job has run, analyze queues a new one', function () {
    config(['queue.default' => 'sync']);
    BookmarkSummarizer::fake(['요약']);
    TagSuggester::fake([['tags' => []]]);

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/analysis")->assertStatus(202);
    Queue::fake();
    $this->postJson("/api/bookmarks/{$this->bookmark->id}/analysis")->assertStatus(202);

    Queue::assertPushed(AnalyzeBookmark::class, 1);
});

test("another user's bookmark can't be analyzed", function () {
    Queue::fake();
    $this->actingAs(User::factory()->create());

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/analysis")->assertNotFound();

    Queue::assertNothingPushed();
});

test('analyses are rate limited per user', function () {
    Queue::fake();

    foreach (range(1, 10) as $i) {
        $this->postJson("/api/bookmarks/{$this->bookmark->id}/analysis")->assertStatus(202);
    }

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/analysis")->assertStatus(429);
});

// Showing and dismissing suggestions

test('a suggestion the user has added as a tag is no longer listed', function () {
    $this->bookmark->forceFill(['suggested_tags' => ['php', 'octane']])->save();

    $this->patchJson("/api/bookmarks/{$this->bookmark->id}", ['tags' => ['php']])
        ->assertOk()
        ->assertJsonPath('suggestedTags', ['octane']);
});

test('dismissing clears the suggestions', function () {
    $this->bookmark->forceFill(['suggested_tags' => ['php']])->save();

    $this->deleteJson("/api/bookmarks/{$this->bookmark->id}/suggested-tags")
        ->assertOk()
        ->assertJsonPath('suggestedTags', []);

    expect($this->bookmark->fresh()->suggested_tags)->toBeNull();
});
