<?php

namespace App\Listeners;

use App\Events\BookmarkPageChanged;

class QueueScreenshot
{
    public function handle(BookmarkPageChanged $event): void
    {
        $event->bookmark->queueScreenshot();
    }
}
