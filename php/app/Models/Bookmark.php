<?php

namespace App\Models;

use App\Jobs\CaptureScreenshot;
use Database\Factories\BookmarkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['url', 'title', 'description', 'favicon_url', 'is_favorite', 'is_public'])]
class Bookmark extends Model
{
    /** @use HasFactory<BookmarkFactory> */
    use HasFactory;

    /** The column defaults, so a model fresh from create() has them too. */
    protected $attributes = [
        'thumbnail_status' => 'none',
        'is_favorite' => false,
        'is_public' => false,
    ];

    protected function casts(): array
    {
        return [
            'is_favorite' => 'boolean',
            'is_public' => 'boolean',
        ];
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
