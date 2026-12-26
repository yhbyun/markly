<?php

namespace App\Http\Controllers\Api;

use App\Ai\Agents\BookmarkSummarizer;
use App\Http\Controllers\Controller;
use App\Http\Resources\BookmarkResource;
use App\Models\Bookmark;
use App\Services\PageText;
use App\Support\Fetch\BlockedUrl;
use App\Support\Fetch\FetchFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Exceptions\AiException;

class BookmarkSummaryController extends Controller
{
    /** Reads the page again, asks the model for a short summary and stores it on the bookmark. */
    public function store(Bookmark $bookmark, PageText $pages): BookmarkResource|JsonResponse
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
            return response()->json(['message' => '요약할 본문이 없는 페이지입니다'], 422);
        }

        try {
            $summary = (string) (new BookmarkSummarizer)->prompt(
                BookmarkSummarizer::promptFor($bookmark->title, $text)
            );
        } catch (AiException|RequestException|ConnectionException $e) {
            report($e);

            return response()->json(['message' => 'AI 요약을 만들지 못했습니다. 잠시 후 다시 시도해주세요'], 502);
        }

        $bookmark->forceFill(['summary' => trim($summary), 'summarized_at' => now()])->save();

        return new BookmarkResource($bookmark->load('tags'));
    }
}
