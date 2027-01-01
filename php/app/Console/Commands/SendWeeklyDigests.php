<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\WeeklyDigest;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Queues a digest for every user who wants one and saved something in the last week. A week with
 * nothing saved sends nothing.
 */
#[Signature('markly:send-digests')]
#[Description('Queue the weekly digest mail')]
class SendWeeklyDigests extends Command
{
    public function handle(): int
    {
        $since = now()->subWeek();
        $count = 0;

        User::where('weekly_digest', true)
            ->whereHas('bookmarks', fn ($query) => $query->where('created_at', '>=', $since))
            ->lazyById()
            ->each(function (User $user) use ($since, &$count) {
                $user->notify(new WeeklyDigest($since));
                $count++;
            });

        $this->info("Queued {$count} digest(s).");

        return self::SUCCESS;
    }
}
