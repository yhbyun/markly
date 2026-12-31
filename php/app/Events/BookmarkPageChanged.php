<?php

namespace App\Events;

use App\Models\Bookmark;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The page behind a bookmark is new: the bookmark was just saved, or its URL changed.
 * Dispatched inside the save's transaction; listeners run only once it commits.
 */
class BookmarkPageChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public Bookmark $bookmark) {}
}
