<?php

namespace App\Policies;

use App\Models\Bookmark;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class BookmarkPolicy
{
    /**
     * Someone else's bookmark answers 404, like one that doesn't exist:
     * a 403 would tell the caller that the id is taken.
     */
    public function manage(User $user, Bookmark $bookmark): Response
    {
        return $user->id === $bookmark->user_id
            ? Response::allow()
            : Response::denyAsNotFound('북마크를 찾을 수 없습니다');
    }
}
