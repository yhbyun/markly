use laravel::event::{Event, listener};
use laravel::storage;

use crate::events::{BookmarkDeleted, BookmarkPageChanged};

/// Marks the thumbnail pending and queues a screenshot of the new page.
#[listener]
pub async fn queue_screenshot(event: Event<BookmarkPageChanged>) -> laravel::Result<()> {
    event.bookmark.clone().queue_screenshot().await
}

/// Queues a summary and tag suggestions. Past the owner's AI budget the bookmark is kept
/// without an analysis (ai_status stays "none").
#[listener]
pub async fn queue_analysis(event: Event<BookmarkPageChanged>) -> laravel::Result<()> {
    event.bookmark.clone().queue_analysis().await?;

    Ok(())
}

/// Removes a deleted bookmark's screenshot file on a queue worker, so deleting a bookmark
/// doesn't wait on the disk.
pub struct DeleteThumbnail;

#[listener(queued, tries = 3)]
impl DeleteThumbnail {
    /// Bookmarks that never had a screenshot don't touch the queue.
    fn should_queue(event: &BookmarkDeleted) -> bool {
        event.thumbnail_path.is_some()
    }

    async fn handle(event: Event<BookmarkDeleted>) -> laravel::Result<()> {
        if let Some(path) = &event.thumbnail_path {
            storage::delete(path).await?;
        }

        Ok(())
    }
}
