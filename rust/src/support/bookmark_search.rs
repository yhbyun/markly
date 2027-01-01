//! The search box's and the assistant's search of one user's bookmarks, by meaning and by words.

use std::future::Future;

use laravel::config::search::{EngineConfig, Search};
use laravel::search::Query;

use crate::models::{Bookmark, Tag};

/// The least ranking score a hybrid match needs. Every bookmark is a little similar to any
/// query, so without it a search for nonsense lists them all; 0.7 drops typo matches.
pub const MIN_SCORE: f64 = 0.65;

/// The search of user `user_id`'s bookmarks for `q`, with the favorite and tag filters. The index holds
/// no tags, so the tag's bookmarks come from the database.
pub async fn query(user_id: u64, q: &str, tag: &str, favorite: bool) -> laravel::Result<Query<Bookmark>> {
    let mut search = Bookmark::search(q)
        .filter(Bookmark::user_id.eq(user_id))
        .when(favorite, |search| search.filter(Bookmark::is_favorite.eq(true)));

    let tag = tag.trim().to_lowercase();
    if !tag.is_empty() {
        let ids = Bookmark::query()
            .filter(Bookmark::user_id.eq(user_id))
            .has_where(Bookmark::tags, Tag::name.eq(tag)).pluck(Bookmark::id).await?;
        search = search.filter(Bookmark::id.is_in(ids));
    }

    Ok(search)
}

/// Run the search by meaning and by words when the engine keeps an index, and by words alone
/// otherwise: the database engine can't compare embeddings on SQLite. When the hybrid search
/// fails, for example because Ollama is down and the query can't be embedded, it logs why and
/// searches by words.
pub async fn run<R, F, Fut>(search: Query<Bookmark>, run: F) -> laravel::Result<R>
where
    F: Fn(Query<Bookmark>) -> Fut,
    Fut: Future<Output = laravel::Result<R>>,
{
    if matches!(laravel::config().section::<Search>().engine, EngineConfig::Database | EngineConfig::Discard) {
        return run(search).await;
    }
    match run(search.clone().hybrid().min_similarity(MIN_SCORE)).await {
        Ok(results) => Ok(results),
        Err(error) => {
            tracing::warn!(%error, "hybrid search failed, searching by words");
            run(search).await
        }
    }
}
