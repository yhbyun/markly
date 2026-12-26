use laravel::ai::Agent;
use laravel::model::update;
use laravel::prelude::*;
use laravel::time::Timestamp;

use crate::ai::BookmarkSummarizer;
use crate::http::handlers::bookmarks;
use crate::models::{Bookmark, BookmarkPolicy, BookmarkResource, User};
use crate::support::fetch::{FetchError, Fetcher};
use crate::support::page_text;

/// Reads the page again, asks the model for a short summary and stores it on the bookmark.
pub async fn store(
    user: Authenticated<User>,
    fetcher: Inject<Fetcher>,
    mut bookmark: Bookmark,
) -> laravel::Result<Json<BookmarkResource>> {
    user.authorize(BookmarkPolicy::manage, &bookmark).await?;

    let text = match page_text::read(&fetcher, &bookmark.url).await {
        Ok(text) => text,
        Err(FetchError::Blocked(_)) => laravel::abort!(400, "허용되지 않는 URL입니다"),
        Err(FetchError::Failed(_)) => laravel::abort!(400, "페이지를 가져오지 못했습니다"),
    };
    if text.is_empty() {
        laravel::abort!(422, "요약할 본문이 없는 페이지입니다");
    }

    let summary = match BookmarkSummarizer.prompt(BookmarkSummarizer::prompt_for(&bookmark.title, &text)).await {
        Ok(response) => response.output.trim().to_owned(),
        Err(error) => {
            tracing::error!(bookmark = bookmark.id, %error, "summary failed");
            laravel::abort!(502, "AI 요약을 만들지 못했습니다. 잠시 후 다시 시도해주세요");
        }
    };

    update!(bookmark { summary: Some(summary), summarized_at: Some(Timestamp::now()) }).await?;

    Ok(Json(bookmarks::resource(bookmark.id).await?))
}
