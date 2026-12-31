use laravel::broadcast;
use laravel::model::update;
use laravel::prelude::*;

use crate::events::BookmarkSaved;
use crate::http::handlers::bookmarks;
use crate::models::{Bookmark, BookmarkPolicy, BookmarkResource, User};

/// Toggles the star on a bookmark...
pub async fn store(user: Authenticated<User>, mut bookmark: Bookmark) -> laravel::Result<Json<BookmarkResource>> {
    user.authorize(BookmarkPolicy::manage, &bookmark).await?;

    let starred = !bookmark.is_favorite;
    update!(bookmark { is_favorite: starred }).await?;
    broadcast::event(BookmarkSaved { bookmark_id: bookmark.id, user_id: bookmark.user_id })
        .to_others()
        .await?;

    Ok(Json(bookmarks::resource(bookmark.id).await?))
}
