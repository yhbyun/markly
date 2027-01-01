use app::jobs::AnalyzeBookmark;
use app::models::{Bookmark, User};
use laravel::http::client;
use laravel::queue;
use laravel::testing::prelude::*;

fn html(title: &str) -> client::FakeResponse {
    client::response().header("content-type", "text/html").body(format!("<title>{title}</title>"))
}

#[laravel::test]
async fn a_page_pasted_again_is_read_from_the_cache_once_for_the_form_and_the_save_together(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let http = client::fake().with("example.com/*", html("Queues"));
    let _queue = queue::fake();
    let meta = json!({ "url": "https://example.com/queues" });

    app.post("/api/meta").acting_as(&user).json(meta.clone()).await.assert_json_path("title", "Queues");
    app.post("/api/meta").acting_as(&user).json(meta.clone()).await.assert_json_path("title", "Queues");
    app.post("/api/bookmarks").acting_as(&user).json(meta).await.assert_created().assert_json_path("title", "Queues");

    http.assert_sent_count(1);
    Ok(())
}

#[laravel::test]
async fn a_page_that_could_not_be_read_is_not_cached(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let _http = client::fake().with("example.com/*", client::sequence().push(500).push(html("Back up")));
    let meta = json!({ "url": "https://example.com/flaky" });

    app.post("/api/meta").acting_as(&user).json(meta.clone()).await.assert_status(400);
    app.post("/api/meta").acting_as(&user).json(meta).await.assert_json_path("title", "Back up");
    Ok(())
}

#[laravel::test]
async fn after_an_hour_the_old_meta_is_served_at_once_and_refreshed_in_the_background(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let http = client::fake().with("example.com/*", client::sequence().push(html("Old")).push(html("New")).push(html("Newest")));
    let meta = || app.post("/api/meta").acting_as(&user).json(json!({ "url": "https://example.com/post" }));
    meta().await.assert_json_path("title", "Old");

    app.travel(2.hours());
    meta().await.assert_json_path("title", "Old");
    // The refresh runs as background work after the response: wait for its request and write.
    for _ in 0..200 {
        if http.sent().len() >= 2 {
            break;
        }
        tokio::time::sleep(std::time::Duration::from_millis(10)).await;
    }
    tokio::time::sleep(std::time::Duration::from_millis(50)).await;
    meta().await.assert_json_path("title", "New");

    // Past a day the value is gone, and the request waits for a fresh read.
    app.travel(48.hours());
    meta().await.assert_json_path("title", "Newest");
    Ok(())
}

#[laravel::test]
async fn pressing_analyze_twice_queues_one_job(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().await?;
    let queue = queue::fake();
    let path = format!("/api/bookmarks/{}/analysis", bookmark.id);

    app.post(&path).acting_as(&user).json(json!({})).await.assert_status(202);
    app.post(&path).acting_as(&user).json(json!({})).await.assert_status(202);

    queue.assert_pushed_times::<AnalyzeBookmark>(1);
    Ok(())
}

#[laravel::test]
async fn a_job_for_a_new_url_is_queued_while_the_old_one_waits(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().url("https://example.com/post").await?;
    let queue = queue::fake();
    let _http = client::fake();

    app.post(&format!("/api/bookmarks/{}/analysis", bookmark.id)).acting_as(&user).json(json!({})).await.assert_status(202);
    app.patch(&format!("/api/bookmarks/{}", bookmark.id)).acting_as(&user).json(json!({ "url": "https://example.com/other" })).await.assert_ok();

    queue.assert_pushed_times::<AnalyzeBookmark>(2);
    Ok(())
}
