<?php

namespace App\Listeners;

use App\Events\BookmarkPageChanged;

/** Past the owner's AI budget the bookmark is kept without an analysis (ai_status stays "none"). */
class QueueAnalysis
{
    public function handle(BookmarkPageChanged $event): void
    {
        $event->bookmark->queueAnalysis();
    }
}
