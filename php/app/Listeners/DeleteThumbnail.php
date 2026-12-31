<?php

namespace App\Listeners;

use App\Events\BookmarkDeleted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Storage;

/** Removes the screenshot file in the background, so deleting a bookmark doesn't wait on the disk. */
class DeleteThumbnail implements ShouldQueue
{
    public int $tries = 3;

    public function shouldQueue(BookmarkDeleted $event): bool
    {
        return $event->thumbnailPath !== null;
    }

    public function handle(BookmarkDeleted $event): void
    {
        Storage::delete($event->thumbnailPath);
    }
}
