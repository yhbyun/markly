<?php

use App\Jobs\CaptureScreenshot;
use App\Models\Bookmark;
use App\Models\User;
use App\Services\Screenshots\ScreenshotFailed;
use App\Services\Screenshots\ScreenshotTaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake();
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

test('a new bookmark queues a screenshot of its url', function () {
    Queue::fake();

    $this->postJson('/api/bookmarks', ['url' => 'https://example.com/a', 'title' => 'A'])
        ->assertJsonPath('thumbnailStatus', 'pending');

    Queue::assertPushed(CaptureScreenshot::class, fn ($job) => $job->url === 'https://example.com/a');
});

test('only a changed url queues a new screenshot', function () {
    Queue::fake();
    $bookmark = Bookmark::factory()->for($this->user)->create(['url' => 'https://example.com/a']);

    $this->patchJson("/api/bookmarks/{$bookmark->id}", ['title' => 'Renamed']);
    Queue::assertNothingPushed();

    $this->patchJson("/api/bookmarks/{$bookmark->id}", ['url' => 'https://example.com/b'])
        ->assertJsonPath('thumbnailStatus', 'pending');
    Queue::assertPushed(CaptureScreenshot::class, fn ($job) => $job->url === 'https://example.com/b');
});

test('retry queues again', function () {
    Queue::fake();
    $bookmark = Bookmark::factory()->for($this->user)->create(['thumbnail_status' => 'failed']);

    $this->postJson("/api/bookmarks/{$bookmark->id}/screenshot")->assertJsonPath('thumbnailStatus', 'pending');

    Queue::assertPushed(CaptureScreenshot::class);
});

test('the job stores the image and replaces the old one', function () {
    Storage::put('thumbnails/old.jpg', 'old');
    $bookmark = Bookmark::factory()->for($this->user)->create(['thumbnail_path' => 'thumbnails/old.jpg']);
    $this->mock(ScreenshotTaker::class, fn (MockInterface $mock) => $mock
        ->expects('capture')->with($bookmark->url)->andReturn(FAKE_JPEG));

    (new CaptureScreenshot($bookmark->id, $bookmark->url))->handle(app(ScreenshotTaker::class));

    $bookmark->refresh();
    expect($bookmark->thumbnail_status)->toBe('ready');
    Storage::assertExists($bookmark->thumbnail_path);
    Storage::assertMissing('thumbnails/old.jpg');

    $this->getJson("/api/bookmarks/{$bookmark->id}")->assertJsonPath('thumbnailUrl', '/'.$bookmark->thumbnail_path);
    $this->get('/'.$bookmark->thumbnail_path)
        ->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

test('a job for an old url does nothing', function () {
    $bookmark = Bookmark::factory()->for($this->user)->create(['url' => 'https://example.com/new', 'thumbnail_status' => 'pending']);
    $this->mock(ScreenshotTaker::class, fn (MockInterface $mock) => $mock->expects('capture')->never());

    (new CaptureScreenshot($bookmark->id, 'https://example.com/old'))->handle(app(ScreenshotTaker::class));

    expect($bookmark->fresh()->thumbnail_status)->toBe('pending');
});

test('a failed capture marks the bookmark failed', function () {
    $bookmark = Bookmark::factory()->for($this->user)->create(['thumbnail_status' => 'pending']);
    $this->mock(ScreenshotTaker::class, fn (MockInterface $mock) => $mock
        ->expects('capture')->andThrow(new ScreenshotFailed('blocked')));

    (new CaptureScreenshot($bookmark->id, $bookmark->url))->handle(app(ScreenshotTaker::class));

    expect($bookmark->fresh()->thumbnail_status)->toBe('failed');
});

test('deleting a bookmark deletes its image', function () {
    Storage::put('thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg', FAKE_JPEG);
    $bookmark = Bookmark::factory()->for($this->user)->create(['thumbnail_path' => 'thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg']);

    $this->deleteJson("/api/bookmarks/{$bookmark->id}")->assertNoContent();

    Storage::assertMissing('thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg');
});

test('only screenshot names are served', function () {
    $this->get('/thumbnails/missing0000000000000000.jpg')->assertNotFound();
    $this->get('/thumbnails/..%2F.env')->assertNotFound();
});
