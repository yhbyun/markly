<?php

use App\Models\Bookmark;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('sweep deletes old files no bookmark uses', function () {
    Storage::fake();
    foreach (['used', 'orphan', 'fresh'] as $name) {
        Storage::put("thumbnails/{$name}.jpg", 'x');
    }
    touch(Storage::path('thumbnails/used.jpg'), now()->subDay()->getTimestamp());
    touch(Storage::path('thumbnails/orphan.jpg'), now()->subDay()->getTimestamp());
    Bookmark::factory()->create(['thumbnail_path' => 'thumbnails/used.jpg']);

    $this->artisan('markly:sweep-thumbnails')->expectsOutputToContain('Deleted 1')->assertSuccessful();

    Storage::assertExists(['thumbnails/used.jpg', 'thumbnails/fresh.jpg']);
    // fresh: a job may be saving it
    Storage::assertMissing('thumbnails/orphan.jpg');
});

test('long pending screenshots are marked failed', function () {
    $stuck = Bookmark::factory()->create(['thumbnail_status' => 'pending', 'updated_at' => now()->subHour()]);
    $running = Bookmark::factory()->create(['thumbnail_status' => 'pending']);

    $this->artisan('markly:fail-stuck-screenshots')->assertSuccessful();

    expect($stuck->fresh()->thumbnail_status)->toBe('failed');
    expect($running->fresh()->thumbnail_status)->toBe('pending');
});

test('the cleanups are scheduled', function () {
    $commands = collect(app(Schedule::class)->events())->map(fn ($event) => $event->command)->implode("\n");

    $this->assertStringContainsString('markly:fail-stuck-screenshots', $commands);
    $this->assertStringContainsString('markly:sweep-thumbnails', $commands);
    $this->assertStringContainsString('queue:prune-failed', $commands);
});
