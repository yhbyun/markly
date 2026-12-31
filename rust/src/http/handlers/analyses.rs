use laravel::model::update;
use laravel::prelude::*;

use crate::events::{self, BookmarkSaved};
use crate::http::handlers::bookmarks;
use crate::models::{Bookmark, BookmarkPolicy, BookmarkResource, User};
use crate::support::ai_budget;

/// "다시 분석" on a card: a fresh summary and fresh tag suggestions, made in the background.
pub async fn store(user: Authenticated<User>, mut bookmark: Bookmark) -> laravel::Result<(StatusCode, Json<BookmarkResource>)> {
    user.authorize(BookmarkPolicy::manage, &bookmark).await?;

    if !bookmark.queue_analysis().await? {
        laravel::abort!(429, ai_budget::MESSAGE);
    }
    // The other tabs show the card as pending until BookmarkProcessed arrives.
    events::broadcast(BookmarkSaved { bookmark_id: bookmark.id, user_id: bookmark.user_id })
        .to_others()
        .await?;

    Ok((StatusCode::ACCEPTED, Json(bookmarks::resource(bookmark.id).await?)))
}

/// Closes the suggestion chips on a card.
pub async fn destroy_suggestions(user: Authenticated<User>, mut bookmark: Bookmark) -> laravel::Result<Json<BookmarkResource>> {
    user.authorize(BookmarkPolicy::manage, &bookmark).await?;

    update!(bookmark { suggested_tags: None::<Vec<String>> }).await?;
    events::broadcast(BookmarkSaved { bookmark_id: bookmark.id, user_id: bookmark.user_id })
        .to_others()
        .await?;

    Ok(Json(bookmarks::resource(bookmark.id).await?))
}
