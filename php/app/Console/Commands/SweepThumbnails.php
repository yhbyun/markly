<?php

namespace App\Console\Commands;

use App\Models\Bookmark;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes screenshot files no bookmark points to: left behind when a worker died between
 * writing the file and saving the bookmark, or when two captures raced. Files younger than
 * an hour are kept, because a running job may be about to save its path.
 */
#[Signature('markly:sweep-thumbnails')]
#[Description('Delete screenshot files no bookmark uses')]
class SweepThumbnails extends Command
{
    public function handle(): int
    {
        // File times come from the real clock, which time travel in tests doesn't move.
        $cutoff = time() - 3600;

        $orphans = collect(Storage::files('thumbnails'))
            ->filter(fn (string $path) => Storage::lastModified($path) < $cutoff)
            ->chunk(500)
            ->flatMap(fn ($paths) => $paths->diff(
                Bookmark::whereIn('thumbnail_path', $paths)->pluck('thumbnail_path')
            ));

        Storage::delete($orphans->all());
        $this->info("Deleted {$orphans->count()} unused screenshot(s).");

        return self::SUCCESS;
    }
}
