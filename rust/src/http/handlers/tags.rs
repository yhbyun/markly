use laravel::prelude::*;
use serde::Serialize;

use crate::models::{Tag, User};

#[derive(Serialize)]
pub struct TagCount {
    name: String,
    count: u64,
}

/// The user's tags with how many bookmarks use each, most used first...
pub async fn index(Authenticated(user): Authenticated<User>) -> laravel::Result<Json<Vec<TagCount>>> {
    let tags = user
        .tags()
        .with_count(Tag::bookmarks)
        .order_by(Tag::bookmarks.count().desc())
        .order_by(Tag::name)
        .get()
        .await?;

    Ok(Json(
        tags.iter()
            .map(|tag| TagCount { name: tag.name.clone(), count: tag.bookmarks.count() as u64 })
            .collect(),
    ))
}
