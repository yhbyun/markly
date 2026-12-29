<?php

namespace App\Ai\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/** Lists one user's tags with how many bookmarks use each. Like SearchBookmarks, the user is fixed. */
class ListTags implements Tool
{
    public function __construct(private User $user) {}

    public function description(): Stringable|string
    {
        return 'Lists the user\'s tags with how many bookmarks use each, most used first (at most 50).';
    }

    public function handle(Request $request): Stringable|string
    {
        $tags = $this->user->tags()
            ->withCount('bookmarks')
            ->orderByDesc('bookmarks_count')
            ->orderBy('name')
            ->limit(50)
            ->get();

        return $tags->isEmpty()
            ? 'The user has no tags yet.'
            : $tags->map(fn ($tag) => "{$tag->name} ({$tag->bookmarks_count})")->implode(', ');
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
