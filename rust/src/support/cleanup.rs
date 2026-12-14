//! The scheduled cleanup: stuck screenshots and thumbnail files nobody points to.

use std::time::{Duration, SystemTime};

use laravel::storage;
use laravel::stream::TryStreamExt;

use crate::models::Bookmark;

/// A screenshot job runs for a minute at most, so a bookmark still pending long after that lost its job
/// (worker killed, queue cleared). Failed, the card offers "다시 시도"; if the lost job runs later, it
/// still sets ready...
pub async fn fail_stuck_screenshots(after: Duration) -> laravel::Result<u64> {
    let cutoff = laravel::now() - after;

    Bookmark::query()
        .filter(Bookmark::thumbnail_status.eq("pending") & Bookmark::updated_at.lt(cutoff))
        .update()
        .thumbnail_status("failed")
        .await
}

/// Deletes screenshot files no bookmark points to. Files younger than `min_age` stay (the command uses an
/// hour): a running job writes its file before it saves the path...
pub async fn sweep_thumbnails(min_age: Duration) -> laravel::Result<usize> {
    let disk = storage::disk("local")?;
    // File times come from the real clock, not the application's (time travel doesn't move them)...
    let cutoff = SystemTime::now() - min_age;

    let mut old = Vec::new();
    let mut files = disk.files("thumbnails");
    while let Some(path) = files.try_next().await? {
        if disk.last_modified(&path).await?.is_some_and(|modified| modified <= cutoff) {
            old.push(path);
        }
    }

    let mut deleted = 0;
    for chunk in old.chunks(500) {
        let used: Vec<Option<String>> = Bookmark::query()
            .filter(Bookmark::thumbnail_path.is_in(chunk))
            .pluck(Bookmark::thumbnail_path)
            .await?;
        for path in chunk {
            if !used.iter().flatten().any(|used| used == path) {
                disk.delete(path).await?;
                deleted += 1;
            }
        }
    }

    Ok(deleted)
}
