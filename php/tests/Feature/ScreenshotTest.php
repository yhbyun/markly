<?php

namespace Tests\Feature;

use App\Jobs\CaptureScreenshot;
use App\Models\Bookmark;
use App\Models\User;
use App\Services\Screenshots\ScreenshotFailed;
use App\Services\Screenshots\ScreenshotTaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

class ScreenshotTest extends TestCase
{
    use RefreshDatabase;

    private const JPEG = "\xFF\xD8\xFF\xE0fake-jpeg";

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake();
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    public function test_a_new_bookmark_queues_a_screenshot_of_its_url(): void
    {
        Queue::fake();

        $this->postJson('/api/bookmarks', ['url' => 'https://example.com/a', 'title' => 'A'])
            ->assertJsonPath('thumbnailStatus', 'pending');

        Queue::assertPushed(CaptureScreenshot::class, fn ($job) => $job->url === 'https://example.com/a');
    }

    public function test_only_a_changed_url_queues_a_new_screenshot(): void
    {
        Queue::fake();
        $bookmark = Bookmark::factory()->for($this->user)->create(['url' => 'https://example.com/a']);

        $this->patchJson("/api/bookmarks/{$bookmark->id}", ['title' => 'Renamed']);
        Queue::assertNothingPushed();

        $this->patchJson("/api/bookmarks/{$bookmark->id}", ['url' => 'https://example.com/b'])
            ->assertJsonPath('thumbnailStatus', 'pending');
        Queue::assertPushed(CaptureScreenshot::class, fn ($job) => $job->url === 'https://example.com/b');
    }

    public function test_retry_queues_again(): void
    {
        Queue::fake();
        $bookmark = Bookmark::factory()->for($this->user)->create(['thumbnail_status' => 'failed']);

        $this->postJson("/api/bookmarks/{$bookmark->id}/screenshot")->assertJsonPath('thumbnailStatus', 'pending');

        Queue::assertPushed(CaptureScreenshot::class);
    }

    public function test_the_job_stores_the_image_and_replaces_the_old_one(): void
    {
        Storage::put('thumbnails/old.jpg', 'old');
        $bookmark = Bookmark::factory()->for($this->user)->create(['thumbnail_path' => 'thumbnails/old.jpg']);
        $this->mock(ScreenshotTaker::class, fn (MockInterface $mock) => $mock
            ->expects('capture')->with($bookmark->url)->andReturn(self::JPEG));

        (new CaptureScreenshot($bookmark->id, $bookmark->url))->handle(app(ScreenshotTaker::class));

        $bookmark->refresh();
        $this->assertSame('ready', $bookmark->thumbnail_status);
        Storage::assertExists($bookmark->thumbnail_path);
        Storage::assertMissing('thumbnails/old.jpg');

        $this->getJson("/api/bookmarks/{$bookmark->id}")->assertJsonPath('thumbnailUrl', '/'.$bookmark->thumbnail_path);
        $this->get('/'.$bookmark->thumbnail_path)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_a_job_for_an_old_url_does_nothing(): void
    {
        $bookmark = Bookmark::factory()->for($this->user)->create(['url' => 'https://example.com/new', 'thumbnail_status' => 'pending']);
        $this->mock(ScreenshotTaker::class, fn (MockInterface $mock) => $mock->expects('capture')->never());

        (new CaptureScreenshot($bookmark->id, 'https://example.com/old'))->handle(app(ScreenshotTaker::class));

        $this->assertSame('pending', $bookmark->fresh()->thumbnail_status);
    }

    public function test_a_failed_capture_marks_the_bookmark_failed(): void
    {
        $bookmark = Bookmark::factory()->for($this->user)->create(['thumbnail_status' => 'pending']);
        $this->mock(ScreenshotTaker::class, fn (MockInterface $mock) => $mock
            ->expects('capture')->andThrow(new ScreenshotFailed('blocked')));

        (new CaptureScreenshot($bookmark->id, $bookmark->url))->handle(app(ScreenshotTaker::class));

        $this->assertSame('failed', $bookmark->fresh()->thumbnail_status);
    }

    public function test_deleting_a_bookmark_deletes_its_image(): void
    {
        Storage::put('thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg', self::JPEG);
        $bookmark = Bookmark::factory()->for($this->user)->create(['thumbnail_path' => 'thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg']);

        $this->deleteJson("/api/bookmarks/{$bookmark->id}")->assertNoContent();

        Storage::assertMissing('thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg');
    }

    public function test_only_screenshot_names_are_served(): void
    {
        $this->get('/thumbnails/missing0000000000000000.jpg')->assertNotFound();
        $this->get('/thumbnails/..%2F.env')->assertNotFound();
    }
}
