<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PageMetaReader;
use App\Support\Fetch\BlockedUrl;
use App\Support\Fetch\FetchFailed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PageMetaController extends Controller
{
    /** The bookmark form calls this when the user pastes a URL, to fill in the title. */
    public function store(Request $request, PageMetaReader $reader): JsonResponse
    {
        $data = $request->validate(
            ['url' => ['required', 'string', 'max:2048', 'url:http,https']],
            ['url.*' => 'http(s) URL을 입력해주세요'],
        );

        try {
            return response()->json($reader->read($data['url']));
        } catch (BlockedUrl) {
            return response()->json(['message' => '허용되지 않는 URL입니다'], 400);
        } catch (FetchFailed) {
            return response()->json(['message' => '페이지 정보를 가져오지 못했습니다'], 400);
        }
    }
}
