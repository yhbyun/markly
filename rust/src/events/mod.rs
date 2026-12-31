use laravel::event::Event;
use laravel::queue::Queueable;

use crate::models::Bookmark;

/// The page behind a bookmark is new: the bookmark was just saved, or its URL changed.
/// Dispatched inside the save's transaction, so listeners run once it commits.
#[derive(Event)]
pub struct BookmarkPageChanged {
    pub bookmark: Bookmark,
}

/// A bookmark is gone. The row no longer exists, so the event carries what listeners need.
/// `Queueable` because a queued listener stores the event until a worker runs it.
#[derive(Event, Queueable)]
pub struct BookmarkDeleted {
    pub bookmark_id: u64,
    pub user_id: u64,
    pub thumbnail_path: Option<String>,
}
