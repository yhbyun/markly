<?php

namespace App\Ai\Tools;

use App\Models\Bookmark;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Searches one user's bookmarks. The user comes from the controller, never from the model:
 * the schema has no user field, so a tool call cannot reach anyone else's bookmarks.
 */
class SearchBookmarks implements Tool
{
    public const LIMIT = 8;

    public function __construct(private User $user) {}

    public function description(): Stringable|string
    {
        return 'Searches the user\'s saved bookmarks by keywords (matched against title, description, '
            .'summary, URL and tag names) and, optionally, by one tag. Returns at most '.self::LIMIT.' bookmarks, newest first.';
    }

    public function handle(Request $request): Stringable|string
    {
        $words = collect(preg_split('/\s+/u', trim((string) $request['query'])))
            ->filter(fn (string $word) => $word !== '')
            ->take(5);
        $tag = mb_strtolower(trim((string) ($request['tag'] ?? '')));

        $bookmarks = $this->user->bookmarks()
            ->with('tags')
            ->when($words->isNotEmpty(), fn ($query) => $query->where(function ($query) use ($words) {
                foreach ($words as $word) {
                    // "!" escapes LIKE's wildcards, so "100%" means the text "100%".
                    $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word).'%';
                    foreach (['title', 'description', 'summary', 'url'] as $column) {
                        $query->orWhereRaw("{$column} like ? escape '!'", [$pattern]);
                    }
                    $query->orWhereHas('tags', fn ($tags) => $tags->whereRaw("name like ? escape '!'", [mb_strtolower($pattern)]));
                }
            }))
            ->when($tag !== '', fn ($query) => $query->whereHas('tags', fn ($tags) => $tags->where('name', $tag)))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get();

        if ($bookmarks->isEmpty()) {
            return 'No bookmarks matched.';
        }

        return $bookmarks->map(fn (Bookmark $b) => self::describe($b))->implode("\n\n");
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()
                ->description('One to five keywords. Any keyword may match. An empty string matches every bookmark, so it can be used with a tag alone.')
                ->required(),
            'tag' => $schema->string()->description('Only bookmarks with this tag, for example "php".'),
        ];
    }

    /** One bookmark as the model sees it. The id is what the answer cites. */
    public static function describe(Bookmark $b): string
    {
        $tags = $b->tags->pluck('name')->implode(', ') ?: '(none)';
        $about = $b->summary ?: $b->description ?: '(no summary yet)';

        return "[#{$b->id}] {$b->title}\nURL: {$b->url}\nTags: {$tags}\nSaved: {$b->created_at->toDateString()}\n"
            .'About: '.Str::limit($about, 400);
    }
}
