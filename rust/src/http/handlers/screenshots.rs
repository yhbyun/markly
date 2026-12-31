use laravel::prelude::*;

use crate::events::{self, BookmarkSaved};
use crate::http::handlers::bookmarks;
use crate::models::{Bookmark, BookmarkPolicy, BookmarkResource, User};

/// "다시 시도" on a card whose screenshot failed...
pub async fn store(user: Authenticated<User>, mut bookmark: Bookmark) -> laravel::Result<Json<BookmarkResource>> {
    user.authorize(BookmarkPolicy::manage, &bookmark).await?;

    bookmark.queue_screenshot().await?;
    // The other tabs show the card as pending until BookmarkProcessed arrives.
    events::broadcast(BookmarkSaved { bookmark_id: bookmark.id, user_id: bookmark.user_id })
        .to_others()
        .await?;

    Ok(Json(bookmarks::resource(bookmark.id).await?))
}
