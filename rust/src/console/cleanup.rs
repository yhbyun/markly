use std::time::Duration;

use laravel::console::{Console, command};

use crate::support::cleanup;

/// Mark screenshots that have been pending for over fifteen minutes as failed...
#[command("markly:fail-stuck-screenshots")]
async fn fail_stuck_screenshots(console: &mut Console) -> laravel::Result<()> {
    let failed = cleanup::fail_stuck_screenshots(Duration::from_secs(15 * 60)).await?;
    console.success(format!("Marked {failed} stuck screenshot(s) failed."));

    Ok(())
}

/// Delete screenshot files that no bookmark uses...
#[command("markly:sweep-thumbnails")]
async fn sweep_thumbnails(console: &mut Console) -> laravel::Result<()> {
    let deleted = cleanup::sweep_thumbnails(Duration::from_secs(3600)).await?;
    console.success(format!("Deleted {deleted} unused screenshot(s)."));

    Ok(())
}
