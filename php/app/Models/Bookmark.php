<?php

namespace App\Models;

use App\Jobs\AnalyzeBookmark;
use App\Jobs\CaptureScreenshot;
use App\Support\AiBudget;
use Closure;
use Database\Factories\BookmarkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Scout\Builder as SearchBuilder;
use Laravel\Scout\Contracts\SupportsSemanticSearch;
use Laravel\Scout\Searchable;
use Throwable;

#[Fillable(['url', 'title', 'description', 'favicon_url', 'is_favorite', 'is_public'])]
class Bookmark extends Model
{
    /** @use HasFactory<BookmarkFactory> */
    use HasFactory, Searchable;

    /** The columns the search index holds text from. */
    public const SEARCHED = ['title', 'description', 'summary', 'url'];

    /**
     * The least ranking score a hybrid match needs. Every bookmark is somewhat similar to any
     * query, so without it "xyzzy" lists them all; 0.7 already drops typo matches.
     */
    public const MIN_SCORE = 0.65;

    /** The column defaults, so a model fresh from create() has them too. */
    protected $attributes = [
        'thumbnail_status' => 'none',
        'ai_status' => 'none',
        'is_favorite' => false,
        'is_public' => false,
    ];

    protected function casts(): array
    {
        return [
            'is_favorite' => 'boolean',
            'is_public' => 'boolean',
            'summarized_at' => 'datetime',
            'suggested_tags' => 'array',
        ];
    }

    /**
     * The search document: the searched text, plus the columns every search filters by. The
     * owner is a filter on every search, so one user never finds another user's bookmarks.
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            ...$this->only(self::SEARCHED),
            'is_favorite' => $this->is_favorite,
        ];
    }

    /** The text the embedding model reads: the words that say what the page is about. */
    public function toSearchableEmbedding(): string
    {
        $text = collect([$this->title, $this->description, $this->summary])->filter()->implode("\n\n");

        return $text !== '' ? $text : $this->url;
    }

    /**
     * One user's search: the owner filter always, then the favorite and tag filters. The index
     * holds no tags, so the tag's bookmarks come from the database.
     */
    public static function searchFor(User $user, string $q, ?string $tag = null, bool $favorite = false): SearchBuilder
    {
        return static::search($q)
            ->where('user_id', $user->id)
            ->when($favorite, fn ($search) => $search->where('is_favorite', true))
            ->when($tag, fn ($search, string $tag) => $search->whereIn('id', $user->bookmarks()
                ->whereHas('tags', fn ($tags) => $tags->where('name', mb_strtolower(trim($tag))))
                ->pluck('bookmarks.id')
                ->all()));
    }

    /**
     * Runs a search by meaning and by words when the engine can, and by words alone when it
     * can't or the query can't be embedded (the embedding server is down, say).
     *
     * @template T
     *
     * @param  Closure(SearchBuilder): T  $run
     * @return T
     */
    public static function runHybrid(SearchBuilder $search, Closure $run): mixed
    {
        if (! $search->model->searchableUsing() instanceof SupportsSemanticSearch) {
            return $run($search);
        }

        try {
            return $run((clone $search)->hybrid(minSimilarity: self::MIN_SCORE));
        } catch (Throwable $e) {
            report($e);

            return $run($search);
        }
    }

    /**
     * Screenshots and status changes save the bookmark too; only a new bookmark or changed
     * text or filters reindex it. An insert records no changes, a later update does.
     */
    public function searchIndexShouldBeUpdated(): bool
    {
        return ($this->wasRecentlyCreated && $this->getChanges() === [])
            || $this->wasChanged([...self::SEARCHED, 'is_favorite']);
    }

    /**
     * Marks the thumbnail pending and queues a screenshot of the current URL, once the
     * surrounding transaction (if any) has committed.
     */
    public function queueScreenshot(): void
    {
        $this->forceFill(['thumbnail_status' => 'pending'])->save();

        CaptureScreenshot::dispatch($this->id, $this->url)->afterCommit();
    }

    /**
     * Marks the AI results pending and queues a summary and tag suggestions for the current
     * URL, once the surrounding transaction (if any) has committed. The old results stay
     * visible until the new ones arrive. Returns false, and queues nothing, when the owner
     * has used up their AI budget.
     */
    public function queueAnalysis(): bool
    {
        if (AiBudget::exceeded($this->user)) {
            return false;
        }

        $this->forceFill(['ai_status' => 'pending'])->save();

        AnalyzeBookmark::dispatch($this->id, $this->url)->afterCommit();

        return true;
    }

    /**
     * Public: a fresh share token, so a link from an earlier share stays dead.
     * Private: no token, and the screenshot gets a new file name, because the old
     * name was visible on the share page.
     */
    public function setPublic(bool $public): void
    {
        if ($public === $this->is_public && ($public === false || $this->share_token)) {
            return;
        }

        $this->forceFill([
            'is_public' => $public,
            'share_token' => $public ? Str::random(22) : null,
        ]);

        // Copy now, delete the old name after the commit: if the transaction rolls back,
        // the row still points at a file that exists.
        $old = $this->thumbnail_path;
        if (! $public && $old) {
            $renamed = 'thumbnails/'.Str::random(22).'.jpg';
            if (Storage::copy($old, $renamed)) {
                $this->thumbnail_path = $renamed;
                DB::afterCommit(fn () => Storage::delete($old));
            }
        }

        $this->save();
    }

    public function shareUrl(): ?string
    {
        return $this->is_public && $this->share_token ? '/s/'.$this->share_token : null;
    }

    /** Where the browser loads the screenshot from. */
    public function thumbnailUrl(): ?string
    {
        return $this->thumbnail_path ? '/'.$this->thumbnail_path : null;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsToMany<Tag, $this> */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }
}
