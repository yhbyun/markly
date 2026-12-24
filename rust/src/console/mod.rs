mod cleanup;

use laravel::schedule::{self, Schedule};
use laravel::time::ToSpan;

#[schedule::tasks]
fn schedule(schedule: &mut Schedule) {
    // The overlap lock outlives a crashed run for 24 hours unless given a shorter time...
    schedule.command("markly:fail-stuck-screenshots").every_ten_minutes().without_overlapping_for(10.minutes());
    schedule.command("markly:sweep-thumbnails").daily().without_overlapping_for(1.hours());
    // Failed jobs older than a week (PHP: queue:prune-failed)...
    schedule.command("queue:flush --hours=168").daily();
}
