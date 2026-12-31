<?php

use App\Events\BookmarkDeleted;
use App\Events\BookmarkPageChanged;
use App\Jobs\AnalyzeBookmark;
use App\Jobs\CaptureScreenshot;
use App\Listeners\DeleteThumbnail;
use App\Listeners\QueueAnalysis;
use App\Listeners\QueueScreenshot;
use App\Models\Bookmark;
use App\Models\User;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

// Which requests dispatch which event

test('saving a bookmark dispatches BookmarkPageChanged', function () {
    Event::fake([BookmarkPageChanged::class]);

    $id = $this->postJson('/api/bookmarks', ['url' => 'https://example.com', 'title' => 'Example'])
        ->assertCreated()
        ->json('id');

    Event::assertDispatchedOnce(BookmarkPageChanged::class, fn ($event) => $event->bookmark->id === $id);
});

test('a new url dispatches it again, other edits do not', function () {
    $bookmark = Bookmark::factory()->for($this->user)->create(['url' => 'https://example.com/a']);
    Event::fake([BookmarkPageChanged::class]);

    $this->patchJson("/api/bookmarks/{$bookmark->id}", ['title' => 'Renamed'])->assertOk();
    Event::assertNotDispatched(BookmarkPageChanged::class);

    $this->patchJson("/api/bookmarks/{$bookmark->id}", ['url' => 'https://example.com/b'])->assertOk();
    Event::assertDispatchedOnce(BookmarkPageChanged::class);
});

test('the event waits for the transaction and a rollback drops it', function () {
    Event::fake([BookmarkPageChanged::class]);
    $bookmark = Bookmark::factory()->for($this->user)->create();

    DB::transaction(function () use ($bookmark) {
        BookmarkPageChanged::dispatch($bookmark);
        Event::assertNotDispatched(BookmarkPageChanged::class);
    });
    Event::assertDispatchedOnce(BookmarkPageChanged::class);

    rescue(fn () => DB::transaction(function () use ($bookmark) {
        BookmarkPageChanged::dispatch($bookmark);
        throw new RuntimeException('roll back');
    }), report: false);
    Event::assertDispatchedOnce(BookmarkPageChanged::class);
});

test('deleting a bookmark dispatches BookmarkDeleted with its image path', function () {
    $bookmark = Bookmark::factory()->for($this->user)->create(['thumbnail_path' => 'thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg']);
    Event::fake([BookmarkDeleted::class]);

    $this->deleteJson("/api/bookmarks/{$bookmark->id}")->assertNoContent();

    Event::assertDispatched(BookmarkDeleted::class, fn ($event) => $event->bookmarkId === $bookmark->id
        && $event->thumbnailPath === 'thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg');
});

// The listeners

test('the page listeners queue a screenshot and an analysis', function () {
    Queue::fake();
    $bookmark = Bookmark::factory()->for($this->user)->create();

    (new QueueScreenshot)->handle(new BookmarkPageChanged($bookmark));
    (new QueueAnalysis)->handle(new BookmarkPageChanged($bookmark));

    Queue::assertPushed(CaptureScreenshot::class);
    Queue::assertPushed(AnalyzeBookmark::class);
    expect($bookmark->fresh())->thumbnail_status->toBe('pending')->ai_status->toBe('pending');
});

test('deleting a bookmark queues the image removal', function () {
    Queue::fake();
    $bookmark = Bookmark::factory()->for($this->user)->create(['thumbnail_path' => 'thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg']);

    $this->deleteJson("/api/bookmarks/{$bookmark->id}")->assertNoContent();

    Queue::assertPushed(CallQueuedListener::class, fn ($job) => $job->class === DeleteThumbnail::class);
});

test('a bookmark without an image queues nothing', function () {
    Queue::fake();
    $bookmark = Bookmark::factory()->for($this->user)->create(['thumbnail_path' => null]);

    $this->deleteJson("/api/bookmarks/{$bookmark->id}")->assertNoContent();

    Queue::assertNotPushed(CallQueuedListener::class);
});

test('the queued listener deletes the image', function () {
    Storage::fake();
    Storage::put('thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg', 'jpeg');

    (new DeleteThumbnail)->handle(new BookmarkDeleted(1, $this->user->id, 'thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg'));

    Storage::assertMissing('thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg');
});
