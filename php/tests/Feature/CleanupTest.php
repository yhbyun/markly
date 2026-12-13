<?php

namespace Tests\Feature;

use App\Models\Bookmark;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CleanupTest extends TestCase
{
    use RefreshDatabase;

    public function test_sweep_deletes_old_files_no_bookmark_uses(): void
    {
        Storage::fake();
        foreach (['used', 'orphan', 'fresh'] as $name) {
            Storage::put("thumbnails/{$name}.jpg", 'x');
        }
        touch(Storage::path('thumbnails/used.jpg'), now()->subDay()->getTimestamp());
        touch(Storage::path('thumbnails/orphan.jpg'), now()->subDay()->getTimestamp());
        Bookmark::factory()->create(['thumbnail_path' => 'thumbnails/used.jpg']);

        $this->artisan('markly:sweep-thumbnails')->expectsOutputToContain('Deleted 1')->assertSuccessful();

        Storage::assertExists(['thumbnails/used.jpg', 'thumbnails/fresh.jpg']); // fresh: a job may be saving it
        Storage::assertMissing('thumbnails/orphan.jpg');
    }

    public function test_long_pending_screenshots_are_marked_failed(): void
    {
        $stuck = Bookmark::factory()->create(['thumbnail_status' => 'pending', 'updated_at' => now()->subHour()]);
        $running = Bookmark::factory()->create(['thumbnail_status' => 'pending']);

        $this->artisan('markly:fail-stuck-screenshots')->assertSuccessful();

        $this->assertSame('failed', $stuck->fresh()->thumbnail_status);
        $this->assertSame('pending', $running->fresh()->thumbnail_status);
    }

    public function test_the_cleanups_are_scheduled(): void
    {
        $commands = collect(app(Schedule::class)->events())->map(fn ($event) => $event->command)->implode("\n");

        $this->assertStringContainsString('markly:fail-stuck-screenshots', $commands);
        $this->assertStringContainsString('markly:sweep-thumbnails', $commands);
        $this->assertStringContainsString('queue:prune-failed', $commands);
    }
}
