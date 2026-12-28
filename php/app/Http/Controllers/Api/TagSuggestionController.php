<?php

namespace App\Http\Controllers\Api;

use App\Ai\Agents\TagSuggester;
use App\Http\Controllers\Controller;
use App\Http\Requests\Bookmarks\BookmarkRequest;
use App\Models\Bookmark;
use App\Services\PageText;
use App\Support\Fetch\BlockedUrl;
use App\Support\Fetch\FetchFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Exceptions\AiException;

class TagSuggestionController extends Controller
{
    /** At most this many suggestions reach the card, whatever the model returns. */
    public const MAX_SUGGESTIONS = 3;

    /** The user's most used tags go into the prompt, so the model can reuse them. */
    public const EXISTING_TAGS_IN_PROMPT = 50;

    /** Reads the page again and asks the model for tags. Nothing is saved: the user picks from the suggestions. */
    public function store(Request $request, Bookmark $bookmark, PageText $pages): JsonResponse
    {
        Gate::authorize('manage', $bookmark);

        try {
            $text = $pages->read($bookmark->url);
        } catch (BlockedUrl) {
            return response()->json(['message' => '허용되지 않는 URL입니다'], 400);
        } catch (FetchFailed) {
            return response()->json(['message' => '페이지를 가져오지 못했습니다'], 400);
        }

        if ($text === '') {
            return response()->json(['message' => '태그를 추천할 본문이 없는 페이지입니다'], 422);
        }

        $existing = $request->user()->tags()
            ->withCount('bookmarks')
            ->orderByDesc('bookmarks_count')
            ->orderBy('name')
            ->limit(self::EXISTING_TAGS_IN_PROMPT)
            ->pluck('name')
            ->all();
        $current = $bookmark->tags()->pluck('name')->all();

        try {
            $response = (new TagSuggester)->prompt(
                TagSuggester::promptFor($bookmark->title, $text, $existing, $current)
            );
        } catch (AiException|RequestException|ConnectionException $e) {
            report($e);

            return response()->json(['message' => 'AI 태그 추천을 만들지 못했습니다. 잠시 후 다시 시도해주세요'], 502);
        }

        $tags = $response['tags'] ?? [];

        // The schema asks for strings, but the reply is still model output: normalize it the way
        // the bookmark form does, drop tags the bookmark has or the form would reject, and cap the count.
        $names = collect(BookmarkRequest::normalizeTags(is_array($tags) ? $tags : []))
            ->reject(fn (string $name) => in_array($name, $current, true) || mb_strlen($name) > 30)
            ->take(self::MAX_SUGGESTIONS)
            ->values();
        // Checked against all of the user's tags, not only the ones that were in the prompt.
        $known = $request->user()->tags()->whereIn('name', $names)->pluck('name')->all();

        $suggestions = $names->map(fn (string $name) => ['name' => $name, 'existing' => in_array($name, $known, true)]);

        return response()->json(['suggestions' => $suggestions]);
    }
}
