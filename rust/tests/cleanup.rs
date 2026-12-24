use std::time::Duration;

use app::models::Bookmark;
use app::support::cleanup;
use laravel::storage;
use laravel::testing::prelude::*;

#[laravel::test]
async fn screenshots_pending_too_long_are_marked_failed(app: Application) -> laravel::Result<()> {
    let stuck = Bookmark::factory().create().thumbnail_status("pending").await?;
    app.travel(11.minutes());
    let fresh = Bookmark::factory().create().thumbnail_status("pending").await?;

    app.command("markly:fail-stuck-screenshots").await.assert_successful();

    app.assert_database_has("bookmarks", json!({ "id": stuck.id, "thumbnail_status": "failed" })).await;
    app.assert_database_has("bookmarks", json!({ "id": fresh.id, "thumbnail_status": "pending" })).await;

    Ok(())
}

#[laravel::test]
async fn the_sweep_deletes_only_files_no_bookmark_uses(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let (used, orphan) = ("thumbnails/used.jpg", "thumbnails/orphan.jpg");
    storage::put(used, "a").await?;
    storage::put(orphan, "b").await?;
    Bookmark::factory().create().thumbnail_path(used).await?;

    // Younger than the minimum age: kept, a job may be about to save its path...
    assert_eq!(cleanup::sweep_thumbnails(Duration::from_secs(3600)).await?, 0);
    assert_eq!(cleanup::sweep_thumbnails(Duration::ZERO).await?, 1);

    disk.assert_exists(used).await;
    disk.assert_missing(orphan).await;
    app.command("markly:sweep-thumbnails").await.assert_successful();

    Ok(())
}

#[laravel::test]
async fn the_cleanup_tasks_are_scheduled(app: Application) {
    app.command("schedule:list")
        .await
        .assert_successful()
        .assert_output_contains("markly:fail-stuck-screenshots")
        .assert_output_contains("markly:sweep-thumbnails")
        .assert_output_contains("queue:flush --hours=168");
}
