use app::jobs::CaptureScreenshot;
use app::models::{Bookmark, User};
use laravel::process::{self, Invocation};
use laravel::queue;
use laravel::storage;
use laravel::testing::prelude::*;

const FAKE_JPEG: &[u8] = b"\xFF\xD8\xFF\xE0fake-jpeg";

/// CHROMIUM_PATH must name an executable; the process fake answers before it runs...
fn app_with_browser() -> Application {
    app::testing::configure().with_env("CHROMIUM_PATH", "/bin/sh").create()
}

/// Answers every Chromium run by writing a JPEG where its --screenshot flag points. The egress proxy is
/// real: it runs in the job's own process...
fn fake_browser() -> process::ProcessFake {
    process::fake().with("*", |run: &Invocation| {
        for arg in run.arguments() {
            if let Some(path) = arg.to_str().and_then(|arg| arg.strip_prefix("--screenshot=")) {
                std::fs::write(path, FAKE_JPEG).unwrap();
            }
        }
        process::result()
    })
}

#[laravel::test]
async fn a_new_bookmark_queues_a_screenshot_of_its_url(app: Application) -> laravel::Result<()> {
    let queue = queue::fake();
    let user = User::factory().create().await?;

    app.post("/api/bookmarks")
        .acting_as(&user)
        .json(json!({ "url": "https://example.com/a", "title": "A" }))
        .await
        .assert_json(json!({ "thumbnailStatus": "pending" }));

    queue.assert_pushed_where::<CaptureScreenshot>(|job| job.url == "https://example.com/a");

    Ok(())
}

#[laravel::test]
async fn only_a_changed_url_queues_a_new_screenshot(app: Application) -> laravel::Result<()> {
    let queue = queue::fake();
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().url("https://example.com/a").await?;
    let path = format!("/api/bookmarks/{}", bookmark.id);

    app.patch(&path).acting_as(&user).json(json!({ "title": "Renamed" })).await.assert_ok();
    app.patch(&path).acting_as(&user).json(json!({ "url": "https://example.com/a" })).await.assert_ok();
    queue.assert_nothing_pushed();

    app.patch(&path)
        .acting_as(&user)
        .json(json!({ "url": "https://example.com/b" }))
        .await
        .assert_json(json!({ "thumbnailStatus": "pending" }));
    queue.assert_pushed_where::<CaptureScreenshot>(|job| job.url == "https://example.com/b");

    Ok(())
}

#[laravel::test]
async fn retry_queues_again(app: Application) -> laravel::Result<()> {
    let queue = queue::fake();
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().thumbnail_status("failed").await?;

    app.post(&format!("/api/bookmarks/{}/screenshot", bookmark.id))
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_json(json!({ "thumbnailStatus": "pending" }));
    queue.assert_pushed_times::<CaptureScreenshot>(1);

    Ok(())
}

#[laravel::test(app = app_with_browser)]
async fn the_job_stores_the_image_and_replaces_the_old_one(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let user = User::factory().create().await?;
    storage::put("thumbnails/old.jpg", "old").await?;
    let bookmark = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .url("https://example.com/page")
        .thumbnail_path("thumbnails/old.jpg")
        .await?;
    let processes = fake_browser();

    app.job(CaptureScreenshot { bookmark_id: bookmark.id, url: bookmark.url.clone() })
        .await
        .assert_succeeded();

    let fresh = Bookmark::find_or_fail(bookmark.id).await?;
    assert_eq!(fresh.thumbnail_status, "ready");
    let thumbnail = fresh.thumbnail_path.expect("a thumbnail path");
    disk.assert_exists(&thumbnail).await;
    disk.assert_missing("thumbnails/old.jpg").await;
    processes.assert_ran_where(|run| {
        let args: Vec<_> = run.arguments().iter().map(|arg| arg.to_string_lossy().into_owned()).collect();
        args.iter().any(|arg| arg == "--proxy-bypass-list=<-loopback>")
            && args.iter().any(|arg| arg == "--disable-quic")
            && args.last().is_some_and(|url| url == "https://example.com/page")
            && run.env("XDG_CONFIG_HOME").is_some()
    });

    app.get(&format!("/{thumbnail}"))
        .await
        .assert_ok()
        .assert_header("content-type", "image/jpeg")
        .assert_header("x-content-type-options", "nosniff");

    Ok(())
}

#[laravel::test(app = app_with_browser)]
async fn a_job_for_an_old_url_does_nothing(app: Application) -> laravel::Result<()> {
    let bookmark = Bookmark::factory()
        .create()
        .url("https://example.com/new")
        .thumbnail_status("pending")
        .await?;
    let processes = fake_browser();

    app.job(CaptureScreenshot { bookmark_id: bookmark.id, url: "https://example.com/old".into() })
        .await
        .assert_succeeded();

    processes.assert_nothing_ran();
    app.assert_database_has("bookmarks", json!({ "id": bookmark.id, "thumbnail_status": "pending" })).await;

    Ok(())
}

#[laravel::test(app = app_with_browser)]
async fn an_internal_url_fails_without_starting_a_browser(app: Application) -> laravel::Result<()> {
    let bookmark = Bookmark::factory().create().url("http://169.254.169.254/").await?;
    let processes = fake_browser();

    app.job(CaptureScreenshot { bookmark_id: bookmark.id, url: bookmark.url.clone() })
        .await
        .assert_succeeded();

    processes.assert_nothing_ran();
    app.assert_database_has("bookmarks", json!({ "id": bookmark.id, "thumbnail_status": "failed" })).await;

    Ok(())
}

#[laravel::test]
async fn deleting_a_bookmark_deletes_its_image(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let user = User::factory().create().await?;
    let file = "thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg";
    storage::put(file, FAKE_JPEG).await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().thumbnail_path(file).await?;

    app.delete(&format!("/api/bookmarks/{}", bookmark.id))
        .acting_as(&user)
        .header("accept", "application/json")
        .await
        .assert_no_content();

    disk.assert_missing(file).await;

    Ok(())
}

#[laravel::test]
async fn only_screenshot_names_are_served(app: Application) {
    app.get("/thumbnails/missing0000000000000000.jpg").await.assert_not_found();
    app.get("/thumbnails/..%2F.env").await.assert_not_found();
    app.get("/thumbnails/short.jpg").await.assert_not_found();
}
