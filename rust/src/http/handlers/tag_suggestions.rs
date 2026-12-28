use laravel::ai::Agent;
use laravel::prelude::*;
use serde::Serialize;

use crate::ai::TagSuggester;
use crate::models::{Bookmark, BookmarkPolicy, Tag, User};
use crate::support::fetch::{FetchError, Fetcher};
use crate::support::page_text;

/// How many suggestions reach the card, whatever the model returns.
const MAX_SUGGESTIONS: usize = 3;
/// How many of the user's most used tags go into the prompt.
const EXISTING_IN_PROMPT: u64 = 50;

/// One suggested tag; `existing` is true when the user already has a tag of that name.
#[derive(Serialize)]
pub struct Suggestion {
    name: String,
    existing: bool,
}

#[derive(Serialize)]
pub struct Suggestions {
    suggestions: Vec<Suggestion>,
}

/// Reads the page again and asks the model for tags. Nothing is saved: the user picks from the suggestions.
pub async fn store(
    Authenticated(user): Authenticated<User>,
    fetcher: Inject<Fetcher>,
    bookmark: Bookmark,
) -> laravel::Result<Json<Suggestions>> {
    user.authorize(BookmarkPolicy::manage, &bookmark).await?;

    let text = match page_text::read(&fetcher, &bookmark.url).await {
        Ok(text) => text,
        Err(FetchError::Blocked(_)) => laravel::abort!(400, "허용되지 않는 URL입니다"),
        Err(FetchError::Failed(_)) => laravel::abort!(400, "페이지를 가져오지 못했습니다"),
    };
    if text.is_empty() {
        laravel::abort!(422, "태그를 추천할 본문이 없는 페이지입니다");
    }

    let existing: Vec<String> = user
        .tags()
        .with_count(Tag::bookmarks)
        .order_by(Tag::bookmarks.count().desc())
        .order_by(Tag::name)
        .limit(EXISTING_IN_PROMPT)
        .pluck(Tag::name)
        .await?;
    let current: Vec<String> = bookmark.tags().pluck(Tag::name).await?;

    let reply = match TagSuggester.prompt(TagSuggester::prompt_for(&bookmark.title, &text, &existing, &current)).await {
        Ok(response) => response.output,
        Err(error) => {
            tracing::error!(bookmark = bookmark.id, %error, "tag suggestion failed");
            laravel::abort!(502, "AI 태그 추천을 만들지 못했습니다. 잠시 후 다시 시도해주세요");
        }
    };

    // The output passed the schema, but it is still model output: normalize it the way the bookmark
    // form does, drop tags the bookmark has or the form would reject, and cap the count.
    let mut names: Vec<String> = Vec::new();
    for tag in reply.tags {
        let name = tag.trim().to_lowercase();
        if name.is_empty() || name.chars().count() > 30 || current.contains(&name) || names.contains(&name) {
            continue;
        }
        names.push(name);
        if names.len() == MAX_SUGGESTIONS {
            break;
        }
    }

    // Checked against all of the user's tags, not only the ones that were in the prompt.
    let known: Vec<String> = if names.is_empty() {
        Vec::new()
    } else {
        user.tags().filter(Tag::name.is_in(names.clone())).pluck(Tag::name).await?
    };

    Ok(Json(Suggestions {
        suggestions: names
            .into_iter()
            .map(|name| Suggestion { existing: known.contains(&name), name })
            .collect(),
    }))
}
