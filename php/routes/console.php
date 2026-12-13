<?php

use Illuminate\Support\Facades\Schedule;

// Run `php artisan schedule:work` locally, or `schedule:run` every minute from cron in production.

Schedule::command('markly:fail-stuck-screenshots')->everyTenMinutes()->withoutOverlapping();
Schedule::command('markly:sweep-thumbnails')->daily()->withoutOverlapping();
Schedule::command('queue:prune-failed', ['--hours' => 24 * 7])->daily();
