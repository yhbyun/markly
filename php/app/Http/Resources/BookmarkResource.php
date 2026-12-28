<?php

namespace App\Http\Resources;

use App\Models\Bookmark;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Bookmark */
class BookmarkResource extends JsonResource
{
    /** Matches `Bookmark` in resources/js/api.ts. */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'url' => $this->url,
            'title' => $this->title,
            'description' => $this->description,
            'thumbnailUrl' => $this->thumbnailUrl(),
            'thumbnailStatus' => $this->thumbnail_status,
            'faviconUrl' => $this->favicon_url,
            'tags' => $this->tags->pluck('name'),
            'isFavorite' => $this->is_favorite,
            'isPublic' => $this->is_public,
            'shareUrl' => $this->shareUrl(),
            'summary' => $this->summary,
            'summarizedAt' => $this->summarized_at?->toIso8601ZuluString('millisecond'),
            'aiStatus' => $this->ai_status,
            // A suggestion the user has since added as a tag is no longer a suggestion.
            'suggestedTags' => array_values(array_diff($this->suggested_tags ?? [], $this->tags->pluck('name')->all())),
            'createdAt' => $this->created_at->toIso8601ZuluString('millisecond'),
            'updatedAt' => $this->updated_at->toIso8601ZuluString('millisecond'),
        ];
    }
}
