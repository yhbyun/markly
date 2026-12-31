use laravel::event::Event;
use laravel::queue::Queueable;

use crate::models::Bookmark;

/// The page behind a bookmark is new: the bookmark was just saved, or its URL changed.
/// Dispatched inside the save's transaction, so listeners run once it commits.
#[derive(Event)]
pub struct BookmarkPageChanged {
    pub bookmark: Bookmark,
}

/// A bookmark was added or edited. The owner's other tabs hear about it and fetch the bookmark,
/// so the payload is only its id.
#[derive(Event)]
#[event(broadcast(private = "users.{user_id}"))]
pub struct BookmarkSaved {
    #[event(rename = "id")]
    pub bookmark_id: u64,
    #[event(skip)]
    pub user_id: u64,
}

/// A bookmark is gone. The row no longer exists, so the event carries what listeners need.
/// `Queueable` because a queued listener stores the event until a worker runs it.
#[derive(Event, Queueable)]
#[event(broadcast(private = "users.{user_id}"))]
pub struct BookmarkDeleted {
    #[event(rename = "id")]
    pub bookmark_id: u64,
    #[event(skip)]
    pub user_id: u64,
    /// The file path stays on the server.
    #[event(skip)]
    pub thumbnail_path: Option<String>,
}
