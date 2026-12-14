use std::time::Duration;

use laravel::console::{Console, command};

use crate::support::cleanup;

/// Mark screenshots that have been pending for over ten minutes as failed...
#[command("markly:fail-stuck-screenshots")]
async fn fail_stuck_screenshots(console: &mut Console) -> laravel::Result<()> {
    let failed = cleanup::fail_stuck_screenshots(Duration::from_secs(600)).await?;
    console.success(format!("{failed} stuck screenshot(s) marked failed."));

    Ok(())
}

/// Delete screenshot files that no bookmark uses...
#[command("markly:sweep-thumbnails")]
async fn sweep_thumbnails(console: &mut Console) -> laravel::Result<()> {
    let deleted = cleanup::sweep_thumbnails(Duration::from_secs(3600)).await?;
    console.success(format!("{deleted} unused thumbnail file(s) deleted."));

    Ok(())
}
