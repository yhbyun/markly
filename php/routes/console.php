<?php

use Illuminate\Support\Facades\Schedule;

// Run `php artisan schedule:work` locally, or `schedule:run` every minute from cron in production.

// The overlap lock outlives a crashed run for 24 hours unless given a shorter time (in minutes).
Schedule::command('markly:fail-stuck-screenshots')->everyTenMinutes()->withoutOverlapping(10);
Schedule::command('markly:sweep-thumbnails')->daily()->withoutOverlapping(60);
Schedule::command('queue:prune-failed', ['--hours' => 24 * 7])->daily();
