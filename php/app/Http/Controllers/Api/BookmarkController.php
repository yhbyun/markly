<?php

namespace App\Http\Controllers\Api;

use App\Events\BookmarkDeleted;
use App\Events\BookmarkPageChanged;
use App\Events\BookmarkSaved;
use App\Http\Controllers\Controller;
use App\Http\Requests\Bookmarks\StoreBookmarkRequest;
use App\Http\Requests\Bookmarks\UpdateBookmarkRequest;
use App\Http\Resources\BookmarkResource;
use App\Models\Bookmark;
use App\Models\User;
use App\Services\PageMetaReader;
use App\Support\AiBudget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class BookmarkController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'tag' => ['nullable', 'string', 'max:30'],
            'favorite' => ['nullable', 'in:1,true'],
            'cursor' => ['nullable', 'string'],
            'limit' => ['integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();
        $limit = (int) ($filters['limit'] ?? 24);

        if (($q = trim($filters['q'] ?? '')) !== '') {
            return $this->search($user, $q, $filters, $limit);
        }

        $query = $user->bookmarks()
            ->when($filters['tag'] ?? null, fn ($query, string $tag) => $query
                ->whereHas('tags', fn ($tags) => $tags->where('name', mb_strtolower(trim($tag)))))
            ->when($filters['favorite'] ?? null, fn ($query) => $query->where('is_favorite', true));

        // Newest first; the id breaks ties between bookmarks saved in the same second.
        $page = (clone $query)->with('tags')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate($limit);

        return response()->json([
            'items' => BookmarkResource::collection($page->items()),
            'total' => $query->count(),
            'nextCursor' => $page->nextCursor()?->encode(),
        ]);
    }

    /**
     * A search box query goes to the search engine, best match first. Its cursor is the next
     * page number: the engine ranks by relevance, so there is no date to continue from.
     *
     * @param  array<string, mixed>  $filters
     */
    private function search(User $user, string $q, array $filters, int $limit): JsonResponse
    {
        $page = max(1, (int) ($filters['cursor'] ?? 1));

        $results = Bookmark::search($q)
            ->where('user_id', $user->id)
            ->when($filters['favorite'] ?? null, fn ($search) => $search->where('is_favorite', true))
            // The index holds no tags: the tag's bookmarks come from the database.
            ->when($filters['tag'] ?? null, fn ($search, string $tag) => $search->whereIn('id', $user->bookmarks()
                ->whereHas('tags', fn ($tags) => $tags->where('name', mb_strtolower(trim($tag))))
                ->pluck('bookmarks.id')
                ->all()))
            ->query(fn ($query) => $query->with('tags'))
            ->paginate($limit, 'page', $page);

        return response()->json([
            'items' => BookmarkResource::collection($results->items()),
            'total' => $results->total(),
            'nextCursor' => $results->hasMorePages() ? (string) ($page + 1) : null,
        ]);
    }

    public function show(Bookmark $bookmark): BookmarkResource
    {
        Gate::authorize('manage', $bookmark);

        return new BookmarkResource($bookmark->load('tags'));
    }

    public function store(StoreBookmarkRequest $request, PageMetaReader $reader): JsonResponse
    {
        $data = $request->validated();
        $user = $request->user();

        // No title: ask the page. A field the user sent (even as null) wins over the page.
        if (blank($data['title'] ?? null)) {
            $meta = rescue(fn () => $reader->read($data['url']), report: false);
            $data['title'] = $meta?->title;
            $data += array_filter(['description' => $meta?->description, 'favicon_url' => $meta?->faviconUrl]);
        }

        $bookmark = DB::transaction(function () use ($user, $data) {
            $bookmark = $user->bookmarks()->create([
                ...Arr::except($data, 'tags'),
                'title' => filled($data['title']) ? $data['title'] : $data['url'],
            ]);
            $this->syncTags($user, $bookmark, $data['tags'] ?? []);
            BookmarkPageChanged::dispatch($bookmark);
            broadcast(new BookmarkSaved($bookmark->id, $user->id))->toOthers();

            return $bookmark;
        });

        return (new BookmarkResource($bookmark->load('tags')))->response()->setStatusCode(201);
    }

    public function update(UpdateBookmarkRequest $request, Bookmark $bookmark): BookmarkResource
    {
        Gate::authorize('manage', $bookmark);
        $data = $request->validated();

        DB::transaction(function () use ($request, $bookmark, $data) {
            $bookmark->update(Arr::except($data, ['tags', 'is_public']));

            if (array_key_exists('is_public', $data)) {
                $bookmark->setPublic($data['is_public']);
            }

            if (array_key_exists('tags', $data)) {
                $this->syncTags($request->user(), $bookmark, $data['tags']);
            }
            // A new URL is a new page: the old screenshot, summary and suggestions are wrong now.
            if ($bookmark->wasChanged('url')) {
                $bookmark->forceFill([
                    'summary' => null, 'summarized_at' => null, 'suggested_tags' => null, 'ai_status' => 'none',
                ])->save();
                BookmarkPageChanged::dispatch($bookmark);
            }
            broadcast(new BookmarkSaved($bookmark->id, $bookmark->user_id))->toOthers();
        });

        return new BookmarkResource($bookmark->load('tags'));
    }

    public function destroy(Request $request, Bookmark $bookmark): Response
    {
        Gate::authorize('manage', $bookmark);

        DB::transaction(function () use ($request, $bookmark) {
            $bookmark->delete();
            $this->deleteUnusedTags($request->user());
            // toOthers: the tab that deleted it has already taken the card away.
            broadcast(new BookmarkDeleted($bookmark->id, $bookmark->user_id, $bookmark->thumbnail_path))->toOthers();
        });

        return response()->noContent();
    }

    /** "다시 시도" on a card whose screenshot failed. */
    public function retryScreenshot(Bookmark $bookmark): BookmarkResource
    {
        Gate::authorize('manage', $bookmark);

        $bookmark->queueScreenshot();
        broadcast(new BookmarkSaved($bookmark->id, $bookmark->user_id))->toOthers();

        return new BookmarkResource($bookmark->load('tags'));
    }

    /** "다시 분석" on a card: a fresh summary and fresh tag suggestions, made in the background. */
    public function analyze(Bookmark $bookmark): JsonResponse
    {
        Gate::authorize('manage', $bookmark);

        if (! $bookmark->queueAnalysis()) {
            return response()->json(['message' => AiBudget::MESSAGE], 429);
        }
        broadcast(new BookmarkSaved($bookmark->id, $bookmark->user_id))->toOthers();

        return (new BookmarkResource($bookmark->load('tags')))->response()->setStatusCode(202);
    }

    /** Closes the suggestion chips on a card. */
    public function dismissSuggestions(Bookmark $bookmark): BookmarkResource
    {
        Gate::authorize('manage', $bookmark);

        $bookmark->forceFill(['suggested_tags' => null])->save();
        broadcast(new BookmarkSaved($bookmark->id, $bookmark->user_id))->toOthers();

        return new BookmarkResource($bookmark->load('tags'));
    }

    public function toggleFavorite(Bookmark $bookmark): BookmarkResource
    {
        Gate::authorize('manage', $bookmark);

        $bookmark->update(['is_favorite' => ! $bookmark->is_favorite]);
        broadcast(new BookmarkSaved($bookmark->id, $bookmark->user_id))->toOthers();

        return new BookmarkResource($bookmark->load('tags'));
    }

    /** @param  list<string>  $names */
    private function syncTags(User $user, Bookmark $bookmark, array $names): void
    {
        $ids = collect($names)->map(fn (string $name) => $user->tags()->firstOrCreate(['name' => $name])->id);

        $bookmark->tags()->sync($ids);
        $this->deleteUnusedTags($user);
    }

    private function deleteUnusedTags(User $user): void
    {
        $user->tags()->whereDoesntHave('bookmarks')->delete();
    }
}
