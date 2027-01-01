use app::ai::{BookmarkSummarizer, TagSuggester, TagSuggestions};
use app::events::{self, BookmarkProcessed, BookmarkSaved};
use app::jobs::{AnalyzeBookmark, CaptureScreenshot};
use app::models::{Bookmark, User};
use laravel::ai::{Agent, Reply};
use laravel::broadcast;
use laravel::http::client;
use laravel::process::{self, Invocation};
use laravel::queue;
use laravel::storage;
use laravel::testing::prelude::*;

const FAKE_JPEG: &[u8] = b"\xFF\xD8\xFF\xE0fake-jpeg";

fn app_with_browser() -> Application {
    app::testing::configure().with_env("CHROMIUM_PATH", "/bin/sh").create()
}

fn fake_browser(exit_code: i32) -> process::ProcessFake {
    process::fake().with("*", move |run: &Invocation| {
        for arg in run.arguments() {
            if let Some(path) = arg.to_str().and_then(|arg| arg.strip_prefix("--screenshot=")) {
                std::fs::write(path, FAKE_JPEG).unwrap();
            }
        }
        process::result().exit_code(exit_code)
    })
}

async fn pending_bookmark() -> laravel::Result<Bookmark> {
    let user = User::factory().create().await?;
    Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .url("https://example.com/post")
        .thumbnail_status("pending")
        .ai_status("pending")
        .await
}

fn page() -> client::HttpFake {
    client::fake().with(
        "example.com/*",
        client::response().header("content-type", "text/html").body("<main><p>Octane keeps the app in memory.</p></main>"),
    )
}

fn analysis(bookmark: &Bookmark) -> AnalyzeBookmark {
    AnalyzeBookmark { bookmark_id: bookmark.id, url: bookmark.url.clone() }
}

fn screenshot(bookmark: &Bookmark) -> CaptureScreenshot {
    CaptureScreenshot { bookmark_id: bookmark.id, url: bookmark.url.clone() }
}

fn assert_processed(broadcasts: &broadcast::BroadcastFake, bookmark: &Bookmark) {
    broadcasts.assert_broadcasted_where::<BookmarkProcessed>(|b| {
        b.payload == json!({ "id": bookmark.id })
            && b.channels == [format!("private-users.{}", bookmark.user_id)]
            && b.queued
    });
}

#[laravel::test]
async fn the_event_goes_to_the_owners_channel_with_the_bookmark_id_only(_app: Application) -> laravel::Result<()> {
    let broadcasts = broadcast::fake();

    BookmarkProcessed { bookmark_id: 7, user_id: 3 }.dispatch().await?;

    let records = broadcasts.broadcast_named("BookmarkProcessed");
    assert_eq!(records.len(), 1);
    assert_eq!(records[0].channels, ["private-users.3"]);
    assert_eq!(records[0].payload, json!({ "id": 7 }));

    Ok(())
}

// Screenshots

#[laravel::test(app = app_with_browser)]
async fn a_stored_screenshot_broadcasts_bookmark_processed(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    let bookmark = pending_bookmark().await?;
    let _processes = fake_browser(0);
    let broadcasts = broadcast::fake();

    app.job(screenshot(&bookmark)).await.assert_succeeded();

    assert_processed(&broadcasts, &bookmark);

    Ok(())
}

#[laravel::test(app = app_with_browser)]
async fn a_failed_screenshot_broadcasts_bookmark_processed_too(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    let bookmark = pending_bookmark().await?;
    let _processes = fake_browser(1);
    let broadcasts = broadcast::fake();

    app.job(screenshot(&bookmark)).await.assert_succeeded();

    app.assert_database_has("bookmarks", json!({ "id": bookmark.id, "thumbnail_status": "failed" })).await;
    assert_processed(&broadcasts, &bookmark);

    Ok(())
}

#[laravel::test(app = app_with_browser)]
async fn a_screenshot_job_for_an_old_url_broadcasts_nothing(app: Application) -> laravel::Result<()> {
    let bookmark = pending_bookmark().await?;
    let _processes = fake_browser(0);
    let broadcasts = broadcast::fake();

    app.job(CaptureScreenshot { bookmark_id: bookmark.id, url: "https://example.com/old".into() })
        .await
        .assert_succeeded();

    broadcasts.assert_nothing_broadcasted();

    Ok(())
}

// Analyses

#[laravel::test]
async fn a_finished_analysis_broadcasts_bookmark_processed(app: Application) -> laravel::Result<()> {
    let bookmark = pending_bookmark().await?;
    let _http = page();
    let _summarizer = BookmarkSummarizer::fake().reply("요약");
    let _suggester = TagSuggester::fake().reply(TagSuggestions { tags: vec!["php".into()] });
    let broadcasts = broadcast::fake();

    app.job(analysis(&bookmark)).await.assert_succeeded();

    app.assert_database_has("bookmarks", json!({ "id": bookmark.id, "ai_status": "ready" })).await;
    assert_processed(&broadcasts, &bookmark);

    Ok(())
}

#[laravel::test]
async fn an_analysis_that_gives_up_broadcasts_bookmark_processed(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    // An internal address is refused before any request, so the job gives up at once.
    let bookmark = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .url("http://169.254.169.254/")
        .ai_status("pending")
        .await?;
    let _summarizer = BookmarkSummarizer::fake();
    let broadcasts = broadcast::fake();

    app.job(analysis(&bookmark)).await.assert_succeeded();

    app.assert_database_has("bookmarks", json!({ "id": bookmark.id, "ai_status": "failed" })).await;
    assert_processed(&broadcasts, &bookmark);

    Ok(())
}

#[laravel::test]
async fn a_try_that_will_be_retried_broadcasts_nothing(app: Application) -> laravel::Result<()> {
    let bookmark = pending_bookmark().await?;
    let _http = page();
    let _summarizer = BookmarkSummarizer::fake().reply("요약");
    let _suggester = TagSuggester::fake().script([Reply::text("php, laravel"), Reply::text("php, laravel")]);
    let broadcasts = broadcast::fake();

    app.job(analysis(&bookmark)).await.assert_failed();

    broadcasts.assert_nothing_broadcasted();

    Ok(())
}

// How it is sent

fn app_with_database_queue() -> Application {
    app::testing::configure()
        .with_envs([
            ("QUEUE_CONNECTION", "database"),
            ("BROADCAST_CONNECTION", "reverb"),
            ("REVERB_APP_ID", "test-app"),
            ("REVERB_APP_KEY", "test-key"),
            ("REVERB_APP_SECRET", "test-secret"),
        ])
        .create()
}

/// Not with the broadcast fake, which doesn't record the queue: a database queue stores each
/// delivery job with its queue name.
#[laravel::test(app = app_with_database_queue)]
async fn broadcasts_go_on_a_queue_of_their_own(app: Application) -> laravel::Result<()> {
    // Saving a bookmark queues its embedding sync, even on the database engine; only the
    // broadcasts count here.
    let bookmark = laravel::search::without_syncing(pending_bookmark).await?;

    events::processed(&bookmark).await?;
    events::broadcast(BookmarkSaved { bookmark_id: bookmark.id, user_id: bookmark.user_id }).await?;

    app.assert_database_count("jobs", 2).await;
    app.assert_database_has("jobs", json!({ "queue": events::BROADCASTS_QUEUE })).await;
    app.assert_database_missing("jobs", json!({ "queue": "default" })).await;

    Ok(())
}

// Starting the work again

#[laravel::test]
async fn retrying_a_screenshot_or_analyzing_again_tells_the_other_tabs(app: Application) -> laravel::Result<()> {
    let bookmark = pending_bookmark().await?;
    let user = User::find_or_fail(bookmark.user_id).await?;
    let _queue = queue::fake();
    let broadcasts = broadcast::fake();
    let path = format!("/api/bookmarks/{}", bookmark.id);

    app.post(&format!("{path}/screenshot")).acting_as(&user).header("X-Socket-ID", "1234.5678").json(json!({})).await.assert_ok();
    app.post(&format!("{path}/analysis"))
        .acting_as(&user)
        .header("X-Socket-ID", "1234.5678")
        .json(json!({}))
        .await
        .assert_status(202);

    broadcasts.assert_broadcasted_times::<BookmarkSaved>(2);
    broadcasts.assert_broadcasted_where::<BookmarkSaved>(|b| b.socket.as_deref() == Some("1234.5678"));

    Ok(())
}

