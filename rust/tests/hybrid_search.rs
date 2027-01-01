//! What the app sends Meilisearch for a search by meaning and by words, with a faked Meilisearch
//! and faked embeddings.

use app::ai::{BookmarkAssistant, SEARCH_LIMIT, search_bookmarks};
use app::models::{Bookmark, User};
use app::support::bookmark_search::MIN_SCORE;
use laravel::ai;
use laravel::http::client::{self, HttpFake, Request};
use laravel::model::Changes;
use laravel::search::Searchable;
use laravel::testing::prelude::*;
use serde_json::Value;

fn app() -> Application {
    app::testing::configure()
        .with_env("SEARCH_ENGINE", "meilisearch")
        .with_env("MEILISEARCH_HOST", "http://meili.test")
        .with_env("SEARCH_QUEUE", "false")
        .with_env("AI_EMBEDDINGS_PROVIDER", "ollama")
        .with_env("OLLAMA_EMBEDDING_MODEL", "paraphrase-multilingual")
        .create()
}

/// A Meilisearch that finds nothing and finishes every task.
fn meilisearch() -> HttpFake {
    client::fake().with(
        "meili.test/*",
        json!({ "hits": [], "totalHits": 0, "estimatedTotalHits": 0, "taskUid": 1, "status": "succeeded" }),
    )
}

fn searches(http: &HttpFake) -> Vec<Value> {
    http.sent().iter().filter(|r: &&Request| r.url().ends_with("/search")).map(Request::data).collect()
}

#[laravel::test(app = app)]
async fn the_search_box_searches_by_meaning_and_by_words(app: Application) -> laravel::Result<()> {
    let http = meilisearch();
    let embeddings = ai::fake_embeddings();
    let user = User::factory().create().await?;

    app.get("/api/bookmarks?q=%EB%B9%B5%20%EA%B5%BD%EA%B8%B0").acting_as(&user).await.assert_ok();

    let sent = searches(&http);
    assert_eq!(sent.len(), 1, "{sent:?}");
    assert_eq!(sent[0]["hybrid"], json!({ "embedder": "embedding", "semanticRatio": 0.5 }));
    assert_eq!(sent[0]["vector"].as_array().map(Vec::len), Some(768));
    assert_eq!(sent[0]["rankingScoreThreshold"], json!(MIN_SCORE));
    assert!(sent[0]["filter"].to_string().contains(&format!("user_id = {}", user.id)), "{}", sent[0]["filter"]);
    embeddings.assert_generated(|r| {
        r.provider == "ollama"
            && r.model == "paraphrase-multilingual"
            && r.dimensions == Some(768)
            && r.texts() == ["빵 굽기"]
    });

    Ok(())
}

#[laravel::test(app = app)]
async fn when_the_query_cant_be_embedded_the_search_box_searches_by_words(app: Application) -> laravel::Result<()> {
    let http = meilisearch();
    let _embeddings = ai::fake_embeddings().prevent_stray_embeddings();
    let user = User::factory().create().await?;

    app.get("/api/bookmarks?q=sourdough").acting_as(&user).await.assert_ok();

    let sent = searches(&http);
    assert_eq!(sent.len(), 1, "{sent:?}");
    assert!(sent[0].get("hybrid").is_none() && sent[0].get("vector").is_none(), "{}", sent[0]);

    Ok(())
}

#[laravel::test(app = app)]
async fn the_assistant_searches_by_meaning_too(_app: Application) -> laravel::Result<()> {
    let http = meilisearch();
    let _embeddings = ai::fake_embeddings();
    let user = User::factory().create().await?;

    search_bookmarks(&BookmarkAssistant { user_id: user.id }, "bread".into(), None).await?;

    let sent = searches(&http);
    assert_eq!(sent.len(), 1, "{sent:?}");
    assert!(sent[0].get("hybrid").is_some(), "{}", sent[0]);
    assert_eq!(sent[0]["hitsPerPage"].as_u64().or(sent[0]["limit"].as_u64()), Some(SEARCH_LIMIT), "{}", sent[0]);

    Ok(())
}

#[laravel::test]
async fn the_database_engine_searches_by_words_without_embedding(app: Application) -> laravel::Result<()> {
    let embeddings = ai::fake_embeddings();
    let user = User::factory().create().await?;
    Bookmark::factory().for_(Bookmark::user, &user).create().title("Sourdough basics").await?;

    app.get("/api/bookmarks?q=sourdough").acting_as(&user).await.assert_ok();

    embeddings.assert_not_generated(|_| true);

    Ok(())
}

#[laravel::test(app = app)]
async fn saving_a_bookmark_sends_its_embedding(app: Application) -> laravel::Result<()> {
    let http = meilisearch();
    let embeddings = ai::fake_embeddings();
    let user = User::factory().create().await?;

    app.post("/api/bookmarks")
        .json(json!({ "url": "https://bread.example/", "title": "Sourdough basics", "description": "Starter and dough" }))
        .acting_as(&user)
        .await
        .assert_created();

    let documents: Vec<Value> = http
        .sent()
        .iter()
        .filter(|r| r.url().ends_with("/documents") || r.url().contains("/documents?"))
        .flat_map(|r| r.data().as_array().cloned().unwrap_or_default())
        .collect();
    let document = documents.iter().find(|d| d["title"] == "Sourdough basics").expect("no document sent");
    assert_eq!(document["_vectors"]["embedding"].as_array().map(Vec::len), Some(768), "{document}");
    embeddings.assert_generated(|r| r.texts() == ["Sourdough basics\n\nStarter and dough"]);

    Ok(())
}

#[laravel::test]
async fn the_embedded_text_leaves_the_url_out_unless_there_is_nothing_else(_app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let with_text = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .url("https://bread.example/")
        .title("Sourdough")
        .description(None::<String>)
        .summary(Some("A starter guide.".to_owned()))
        .await?;
    assert_eq!(with_text.embedding_input().as_deref(), Some("Sourdough\n\nA starter guide."));

    let bare = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .url("https://bare.example/")
        .title("  ")
        .description(None::<String>)
        .summary(None::<String>)
        .await?;
    assert_eq!(bare.embedding_input().as_deref(), Some("https://bare.example/"));

    Ok(())
}

#[laravel::test]
async fn only_updates_to_indexed_columns_sync_the_bookmark(_app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let before = Bookmark::factory().for_(Bookmark::user, &user).create().await?;

    let mut title = before.clone();
    title.title = "New title".into();
    let mut favorite = before.clone();
    favorite.is_favorite = !before.is_favorite;
    let mut screenshot = before.clone();
    screenshot.thumbnail_status = "ready".into();
    screenshot.thumbnail_path = Some("thumbs/1.png".into());
    let mut analysis = before.clone();
    analysis.ai_status = "done".into();

    assert!(before.needs_reindex(&Changes::between(before.clone(), title)));
    assert!(before.needs_reindex(&Changes::between(before.clone(), favorite)));
    assert!(!before.needs_reindex(&Changes::between(before.clone(), screenshot)));
    assert!(!before.needs_reindex(&Changes::between(before.clone(), analysis)));

    Ok(())
}
