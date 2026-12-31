use laravel::broadcast::{self, Broadcast, PendingBroadcast};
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

/// A queue worker finished a bookmark's screenshot or AI analysis, or gave up on it. Every open
/// tab of the owner hears about it, including the one that saved the bookmark, and fetches the
/// bookmark again.
///
/// Queued like the other broadcasts, not published from inside the job: if Reverb is down, only
/// the delivery job fails, and the screenshot or summary the job just stored stays.
#[derive(Event)]
#[event(broadcast(private = "users.{user_id}"))]
pub struct BookmarkProcessed {
    #[event(rename = "id")]
    pub bookmark_id: u64,
    #[event(skip)]
    pub user_id: u64,
}

/// The queue broadcasts go on. Run the worker with `--queue=broadcasts,asks,default`.
pub const BROADCASTS_QUEUE: &str = "broadcasts";

/// Starts a broadcast whose delivery job goes on its own queue, which the worker empties first: on
/// the default queue it would wait behind the screenshot and analysis jobs the same save queued.
pub fn broadcast<E: Broadcast>(event: E) -> PendingBroadcast<E> {
    broadcast::event(event).on_queue(BROADCASTS_QUEUE)
}

/// Tells the owner's tabs a worker is done with the bookmark.
pub async fn processed(bookmark: &Bookmark) -> laravel::Result<()> {
    broadcast(BookmarkProcessed { bookmark_id: bookmark.id, user_id: bookmark.user_id }).await
}
