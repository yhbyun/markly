<?php

namespace App\Jobs;

use App\Events\BookmarkProcessed;
use App\Models\Bookmark;
use App\Services\Screenshots\ScreenshotFailed;
use App\Services\Screenshots\ScreenshotTaker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Screenshots a bookmark's page for its thumbnail. Carries the URL it was queued for:
 * if the bookmark's URL changed meanwhile, a newer job owns the thumbnail and this one
 * does nothing.
 */
class CaptureScreenshot implements ShouldQueue
{
    use Queueable;

    /** A page that fails once will most likely fail again: retry by hand from the card. */
    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $bookmarkId, public string $url) {}

    public function handle(ScreenshotTaker $taker): void
    {
        if (! $this->current()) {
            return;
        }

        try {
            $jpeg = $taker->capture($this->url);
        } catch (ScreenshotFailed $e) {
            Log::warning('Screenshot failed', ['bookmark' => $this->bookmarkId, 'error' => $e->getMessage()]);
            $this->markFailed();

            return;
        }

        $path = 'thumbnails/'.Str::random(22).'.jpg';
        Storage::put($path, $jpeg);

        // Check again inside the transaction: the URL may have changed while Chromium ran.
        $previous = DB::transaction(function () use ($path) {
            $bookmark = $this->current(lock: true);
            if (! $bookmark) {
                return false;
            }
            $previous = $bookmark->thumbnail_path;
            $bookmark->forceFill(['thumbnail_path' => $path, 'thumbnail_status' => 'ready'])->save();
            BookmarkProcessed::dispatch($bookmark->id, $bookmark->user_id);

            return $previous;
        });

        Storage::delete($previous === false ? $path : array_filter([$previous]));
    }

    public function failed(?Throwable $e): void
    {
        $this->markFailed();
    }

    private function current(bool $lock = false): ?Bookmark
    {
        return Bookmark::whereKey($this->bookmarkId)
            ->where('url', $this->url)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
    }

    private function markFailed(): void
    {
        $bookmark = $this->current();
        if (! $bookmark) {
            return;
        }
        $previous = $bookmark->thumbnail_path;
        $bookmark->forceFill(['thumbnail_path' => null, 'thumbnail_status' => 'failed'])->save();
        BookmarkProcessed::dispatch($bookmark->id, $bookmark->user_id);
        if ($previous) {
            Storage::delete($previous);
        }
    }
}
