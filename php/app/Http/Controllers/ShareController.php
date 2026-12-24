<?php

namespace App\Http\Controllers;

use App\Http\Resources\BookmarkResource;
use App\Models\Bookmark;
use Inertia\Inertia;
use Inertia\Response;

class ShareController extends Controller
{
    /** Anyone with the link sees the bookmark, but none of the owner's other data. */
    public function show(string $token): Response
    {
        $bookmark = Bookmark::with(['tags', 'user'])
            ->where('share_token', $token)
            ->where('is_public', true)
            ->firstOr(fn () => abort(404, '공유된 북마크를 찾을 수 없습니다'));

        return Inertia::render('SharedBookmark', [
            // Matches `PublicBookmark` in resources/js/api.ts.
            'bookmark' => collect((new BookmarkResource($bookmark))->resolve())
                ->only(['url', 'title', 'description', 'thumbnailUrl', 'thumbnailStatus', 'faviconUrl', 'tags', 'createdAt']),
            'owner' => ['name' => $bookmark->user->name],
        ]);
    }
}
