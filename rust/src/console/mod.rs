mod cleanup;

use laravel::schedule::{self, Schedule};

#[schedule::tasks]
fn schedule(schedule: &mut Schedule) {
    schedule.command("markly:fail-stuck-screenshots").every_ten_minutes().without_overlapping();
    schedule.command("markly:sweep-thumbnails").daily().without_overlapping();
    // Failed jobs older than a week (PHP: queue:prune-failed)...
    schedule.command("queue:flush --hours=168").daily();
}
