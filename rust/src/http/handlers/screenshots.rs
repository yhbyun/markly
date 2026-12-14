use laravel::prelude::*;

use crate::http::handlers::bookmarks;
use crate::models::{Bookmark, BookmarkPolicy, BookmarkResource, User};

/// "다시 시도" on a card whose screenshot failed...
pub async fn store(user: Authenticated<User>, mut bookmark: Bookmark) -> laravel::Result<Json<BookmarkResource>> {
    user.authorize(BookmarkPolicy::manage, &bookmark).await?;

    bookmark.queue_screenshot().await?;

    Ok(Json(bookmarks::resource(bookmark.id).await?))
}
