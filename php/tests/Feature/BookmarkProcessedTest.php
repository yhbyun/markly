<?php

use App\Ai\Agents\BookmarkSummarizer;
use App\Ai\Agents\TagSuggester;
use App\Events\BookmarkProcessed;
use App\Events\BookmarkSaved;
use App\Jobs\AnalyzeBookmark;
use App\Jobs\CaptureScreenshot;
use App\Models\Bookmark;
use App\Models\User;
use App\Services\PageText;
use App\Services\Screenshots\ScreenshotFailed;
use App\Services\Screenshots\ScreenshotTaker;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake();
    $this->user = User::factory()->create();
    $this->bookmark = Bookmark::factory()->for($this->user)->create([
        'url' => 'https://example.com/post',
        'title' => 'Octane 소개',
        'thumbnail_status' => 'pending',
        'ai_status' => 'pending',
    ]);
    Http::fake(['example.com/*' => Http::response(
        '<main><p>Octane keeps the app in memory.</p></main>', 200, ['Content-Type' => 'text/html'],
    )]);
});

function capture(Bookmark $bookmark, ?string $url = null): void
{
    (new CaptureScreenshot($bookmark->id, $url ?? $bookmark->url))->handle(app(ScreenshotTaker::class));
}

function analyzeNow(Bookmark $bookmark, ?string $url = null): void
{
    (new AnalyzeBookmark($bookmark->id, $url ?? $bookmark->url))->handle(app(PageText::class));
}

function processedFor(Bookmark $bookmark): Closure
{
    return fn (BookmarkProcessed $e) => $e->bookmarkId === $bookmark->id && $e->userId === $bookmark->user_id;
}

test('the event goes to the owner\'s channel with the bookmark id only', function () {
    $event = new BookmarkProcessed(7, $this->user->id);

    expect($event->broadcastOn()->name)->toBe("private-users.{$this->user->id}")
        ->and($event->broadcastWith())->toBe(['id' => 7])
        ->and($event->broadcastAs())->toBe('BookmarkProcessed');
});

// Screenshots

test('a stored screenshot broadcasts BookmarkProcessed', function () {
    Event::fake([BookmarkProcessed::class]);
    $this->mock(ScreenshotTaker::class, fn (MockInterface $mock) => $mock->expects('capture')->andReturn(FAKE_JPEG));

    capture($this->bookmark);

    Event::assertDispatched(BookmarkProcessed::class, processedFor($this->bookmark));
});

test('a failed screenshot broadcasts BookmarkProcessed too', function () {
    Event::fake([BookmarkProcessed::class]);
    $this->mock(ScreenshotTaker::class, fn (MockInterface $mock) => $mock
        ->expects('capture')->andThrow(new ScreenshotFailed('blocked')));

    capture($this->bookmark);

    expect($this->bookmark->fresh()->thumbnail_status)->toBe('failed');
    Event::assertDispatched(BookmarkProcessed::class, processedFor($this->bookmark));
});

test('a screenshot job for an old url broadcasts nothing', function () {
    Event::fake([BookmarkProcessed::class]);
    $this->mock(ScreenshotTaker::class, fn (MockInterface $mock) => $mock->expects('capture')->never());

    capture($this->bookmark, 'https://example.com/old');

    Event::assertNotDispatched(BookmarkProcessed::class);
});

// Analyses

test('a finished analysis broadcasts BookmarkProcessed', function () {
    Event::fake([BookmarkProcessed::class]);
    BookmarkSummarizer::fake(['Octane은 앱을 메모리에 올려 둔다.']);
    TagSuggester::fake([['tags' => ['php']]]);

    analyzeNow($this->bookmark);

    expect($this->bookmark->fresh()->ai_status)->toBe('ready');
    Event::assertDispatched(BookmarkProcessed::class, processedFor($this->bookmark));
});

test('an analysis that gives up broadcasts BookmarkProcessed', function () {
    Event::fake([BookmarkProcessed::class]);
    Http::fake(['example.org/*' => fn () => throw new ConnectionException('down')]);
    $this->bookmark->update(['url' => 'https://example.org/down']);

    analyzeNow($this->bookmark);

    expect($this->bookmark->fresh()->ai_status)->toBe('failed');
    Event::assertDispatched(BookmarkProcessed::class, processedFor($this->bookmark));
});

test('an analysis that fails its last try broadcasts BookmarkProcessed', function () {
    Event::fake([BookmarkProcessed::class]);

    (new AnalyzeBookmark($this->bookmark->id, $this->bookmark->url))->failed(new ConnectionException('overloaded'));

    Event::assertDispatched(BookmarkProcessed::class, processedFor($this->bookmark));
});

test('a try that will be retried broadcasts nothing', function () {
    Event::fake([BookmarkProcessed::class]);
    BookmarkSummarizer::fake([fn () => throw new ConnectionException('overloaded')]);

    expect(fn () => analyzeNow($this->bookmark))->toThrow(ConnectionException::class);

    Event::assertNotDispatched(BookmarkProcessed::class);
});

test('an analysis job for an old url broadcasts nothing', function () {
    Event::fake([BookmarkProcessed::class]);
    BookmarkSummarizer::fake();
    TagSuggester::fake();

    analyzeNow($this->bookmark, 'https://example.com/old');

    Event::assertNotDispatched(BookmarkProcessed::class);
});

// How it is sent

test('the broadcast is a job of its own on the broadcasts queue', function () {
    Queue::fake();
    $this->mock(ScreenshotTaker::class, fn (MockInterface $mock) => $mock->expects('capture')->andReturn(FAKE_JPEG));

    capture($this->bookmark);

    Queue::assertPushedOn('broadcasts', BroadcastEvent::class, fn (BroadcastEvent $job) => $job->event instanceof BookmarkProcessed);
});

test('a broadcast that fails leaves the stored screenshot alone', function () {
    // Reverb down: the broadcast job throws when it runs.
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.options.port' => 1]);
    config(['queue.default' => 'database']);
    $this->mock(ScreenshotTaker::class, fn (MockInterface $mock) => $mock->expects('capture')->andReturn(FAKE_JPEG));

    capture($this->bookmark);

    expect($this->bookmark->fresh()->thumbnail_status)->toBe('ready');
    $this->artisan('queue:work', ['--queue' => 'broadcasts', '--once' => true, '--tries' => 1]);
    expect($this->bookmark->fresh()->thumbnail_status)->toBe('ready')
        ->and(DB::table('failed_jobs')->count())->toBe(1);
});

// Starting the work again

test('retrying a screenshot or analyzing again tells the other tabs it is pending', function () {
    Queue::fake();
    Event::fake([BookmarkSaved::class]);
    $this->actingAs($this->user);

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/screenshot", [], ['X-Socket-ID' => '1234.5678'])->assertOk();
    $this->postJson("/api/bookmarks/{$this->bookmark->id}/analysis", [], ['X-Socket-ID' => '1234.5678'])->assertStatus(202);

    Event::assertDispatchedTimes(BookmarkSaved::class, 2);
    Event::assertDispatched(BookmarkSaved::class, fn (BookmarkSaved $e) => $e->socket === '1234.5678');
});
