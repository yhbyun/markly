<?php

namespace App\Console\Commands;

use App\Models\Bookmark;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * A screenshot job runs for a minute at most. A bookmark still "pending" long after that lost
 * its job (worker killed, queue flushed) and would show a spinner forever: mark it failed, so
 * the card offers "다시 시도".
 */
#[Signature('markly:fail-stuck-screenshots {--minutes=15}')]
#[Description('Mark screenshots pending for too long as failed')]
class FailStuckScreenshots extends Command
{
    public function handle(): int
    {
        $count = Bookmark::where('thumbnail_status', 'pending')
            ->where('updated_at', '<', now()->subMinutes((int) $this->option('minutes')))
            ->update(['thumbnail_status' => 'failed']);

        $this->info("Marked {$count} stuck screenshot(s) failed.");

        return self::SUCCESS;
    }
}
