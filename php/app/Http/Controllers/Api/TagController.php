<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TagController extends Controller
{
    /** The user's tags with how many bookmarks use each, most used first. */
    public function index(Request $request): JsonResponse
    {
        $tags = $request->user()->tags()
            ->withCount('bookmarks')
            ->orderByDesc('bookmarks_count')
            ->orderBy('name')
            ->get()
            ->map(fn ($tag) => ['name' => $tag->name, 'count' => $tag->bookmarks_count]);

        return response()->json($tags);
    }
}
