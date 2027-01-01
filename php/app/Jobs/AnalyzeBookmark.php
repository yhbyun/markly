<?php

namespace App\Jobs;

use App\Ai\Agents\BookmarkSummarizer;
use App\Ai\Agents\TagSuggester;
use App\Events\BookmarkProcessed;
use App\Models\Bookmark;
use App\Services\PageText;
use App\Support\AiBudget;
use App\Support\Fetch\BlockedUrl;
use App\Support\Fetch\FetchFailed;
use App\Support\SuggestedTags;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads a bookmark's page once and asks the models for a summary and for tag suggestions.
 * Carries the URL it was queued for: if the bookmark's URL changed meanwhile, a newer job
 * owns the results and this one does nothing.
 *
 * Unique per bookmark and URL: pressing "analyze" twice, or the listener and the button together,
 * queue one job, not two rounds of paid model calls. The lock is a cache lock, held until the job
 * finishes or fails for good, so a job for a new URL still gets through.
 */
class AnalyzeBookmark implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** A model call can fail for a moment (rate limit, overload): try again later. */
    public int $tries = 3;

    public int $timeout = 90;

    /** The user's most used tags go into the tag prompt, so the model can reuse them. */
    public const EXISTING_TAGS_IN_PROMPT = 50;

    /** Seconds before the lock expires on its own, in case a worker dies holding it: longer than three tries and their backoff. */
    public int $uniqueFor = 600;

    public function __construct(public int $bookmarkId, public string $url) {}

    public function uniqueId(): string
    {
        return $this->bookmarkId.':'.hash('sha256', $this->url);
    }

    /** @return list<int> seconds to wait before the second and third try */
    public function backoff(): array
    {
        return [10, 30];
    }

    public function handle(PageText $pages): void
    {
        $bookmark = $this->current();
        if (! $bookmark) {
            return;
        }

        // Checked again here: jobs queued before the user ran out would otherwise all run.
        if (AiBudget::exceeded($bookmark->user)) {
            Log::info('Analysis skipped: AI budget used up', ['bookmark' => $this->bookmarkId]);
            $this->markFailed();

            return;
        }

        // A page that can't be read now won't be readable on the next try either.
        try {
            $text = $pages->read($this->url);
        } catch (BlockedUrl|FetchFailed $e) {
            Log::warning('Analysis failed: page not read', ['bookmark' => $this->bookmarkId, 'error' => $e->getMessage()]);
            $this->markFailed();

            return;
        }
        if ($text === '') {
            $this->markFailed();

            return;
        }

        $existing = $bookmark->user->tags()
            ->withCount('bookmarks')
            ->orderByDesc('bookmarks_count')
            ->orderBy('name')
            ->limit(self::EXISTING_TAGS_IN_PROMPT)
            ->pluck('name')
            ->all();
        $current = $bookmark->tags()->pluck('name')->all();

        // Model errors are thrown: the queue tries again after the backoff, and failed() runs after the last try.
        // Each run is recorded as soon as it returns, so a retry after the second call
        // fails still counts the first one.
        $summarized = (new BookmarkSummarizer)->prompt(
            BookmarkSummarizer::promptFor($bookmark->title, $text)
        );
        AiBudget::record($bookmark->user, 'summary', $summarized->usage, $summarized->meta->model);
        $summary = trim($summarized->text);

        $reply = (new TagSuggester)->prompt(
            TagSuggester::promptFor($bookmark->title, $text, $existing, $current)
        );
        AiBudget::record($bookmark->user, 'tags', $reply->usage, $reply->meta->model);
        $suggested = SuggestedTags::clean($reply['tags'] ?? [], $current);

        // Check again inside the transaction: the URL may have changed while the models ran.
        DB::transaction(function () use ($summary, $suggested) {
            $bookmark = $this->current(lock: true);
            if (! $bookmark) {
                return;
            }
            $bookmark->forceFill([
                'summary' => $summary,
                'summarized_at' => now(),
                'suggested_tags' => $suggested,
                'ai_status' => 'ready',
            ])->save();
            // Held until the transaction commits, so a tab that fetches the bookmark sees the summary.
            BookmarkProcessed::dispatch($bookmark->id, $bookmark->user_id);
        });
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
        $bookmark->forceFill(['ai_status' => 'failed'])->save();
        BookmarkProcessed::dispatch($bookmark->id, $bookmark->user_id);
    }
}
