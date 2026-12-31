<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A bookmark is gone. The row no longer exists, so the event carries what listeners need. */
class BookmarkDeleted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public int $bookmarkId,
        public int $userId,
        public ?string $thumbnailPath,
    ) {}
}
