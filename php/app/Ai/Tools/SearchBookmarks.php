<?php

namespace App\Ai\Tools;

use App\Models\Bookmark;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Collection;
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
        return 'Searches the user\'s saved bookmarks by meaning and by words (title, description, summary, URL) '
            .'and, optionally, by one tag. Returns at most '.self::LIMIT.' bookmarks, best match first.';
    }

    public function handle(Request $request): Stringable|string
    {
        $bookmarks = self::search($this->user, (string) $request['query'], (string) ($request['tag'] ?? ''));

        if ($bookmarks->isEmpty()) {
            return 'No bookmarks matched.';
        }

        return $bookmarks->map(fn (Bookmark $b) => self::describe($b))->implode("\n\n");
    }

    /**
     * The user's bookmarks that match the query by meaning and by words, best match first, and
     * if given, the tag. An empty query lists the tag's bookmarks, newest first. The MCP server's
     * search tool runs the same query.
     *
     * @return Collection<int, Bookmark>
     */
    public static function search(User $user, string $query, string $tag = ''): Collection
    {
        $query = trim($query);
        $tag = trim($tag);

        if ($query === '') {
            return $user->bookmarks()
                ->with('tags')
                ->when($tag !== '', fn ($q) => $q->whereHas('tags', fn ($tags) => $tags->where('name', mb_strtolower($tag))))
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(self::LIMIT)
                ->get();
        }

        $search = Bookmark::searchFor($user, $query, $tag !== '' ? $tag : null)
            ->query(fn ($q) => $q->with('tags'))
            ->take(self::LIMIT);

        return Bookmark::runHybrid($search, fn ($search) => $search->get());
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()
                ->description('What to look for, in words or a short phrase in any language. An empty string matches every bookmark, so it can be used with a tag alone.')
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
