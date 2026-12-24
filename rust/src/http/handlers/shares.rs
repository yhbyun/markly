use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use serde_json::json;

use crate::models::Bookmark;

/// Lets anyone with the link see the bookmark, and none of the owner's other data. An unknown token
/// renders the Inertia error page (HandleInertiaRequests::error_page)...
pub async fn show(Params(token): Params<String>) -> laravel::Result<Page> {
    let bookmark = Bookmark::query()
        .with((Bookmark::tags, Bookmark::user))
        .filter(Bookmark::share_token.eq(&token) & Bookmark::is_public.eq(true))
        .first()
        .await?
        .or_abort(404)?;

    Ok(inertia::render(
        "SharedBookmark",
        props! {
            bookmark => bookmark.public(),
            owner => json!({ "name": bookmark.user.name }),
        },
    ))
}
