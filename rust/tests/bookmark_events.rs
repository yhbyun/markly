use app::events::{BookmarkDeleted, BookmarkPageChanged};
use app::jobs::{AnalyzeBookmark, CaptureScreenshot};
use app::listeners::{DeleteThumbnail, queue_analysis, queue_screenshot};
use app::models::{Bookmark, User};
use laravel::db;
use laravel::event::{self, Queued};
use laravel::queue;
use laravel::storage;
use laravel::testing::prelude::*;
use serde_json::json;

const IMAGE: &str = "thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg";

// Which requests dispatch which event

#[laravel::test]
async fn saving_a_bookmark_dispatches_bookmark_page_changed(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let events = event::fake().only::<BookmarkPageChanged>();

    let saved = app
        .post("/api/bookmarks")
        .acting_as(&user)
        .json(json!({ "url": "https://example.com", "title": "Example" }))
        .await
        .assert_created()
        .json();
    let id = saved["id"].as_u64().unwrap();

    events.assert_dispatched_times::<BookmarkPageChanged>(1);
    events.assert_dispatched_where::<BookmarkPageChanged>(|event| event.bookmark.id == id);

    Ok(())
}

#[laravel::test]
async fn a_new_url_dispatches_it_again_other_edits_do_not(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .url("https://example.com/a")
        .await?;
    let events = event::fake().only::<BookmarkPageChanged>();
    let path = format!("/api/bookmarks/{}", bookmark.id);

    app.patch(&path)
        .acting_as(&user)
        .json(json!({ "title": "Renamed" }))
        .await
        .assert_ok();
    events.assert_not_dispatched::<BookmarkPageChanged>();

    app.patch(&path)
        .acting_as(&user)
        .json(json!({ "url": "https://example.com/b" }))
        .await
        .assert_ok();
    events.assert_dispatched_times::<BookmarkPageChanged>(1);

    Ok(())
}

#[laravel::test]
async fn the_event_waits_for_the_transaction_and_a_rollback_drops_it(_app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().await?;
    let events = event::fake().only::<BookmarkPageChanged>();

    db::transaction(async |_tx| {
        BookmarkPageChanged {
            bookmark: bookmark.clone(),
        }
        .dispatch()
        .await?;
        events.assert_not_dispatched::<BookmarkPageChanged>();
        Ok(())
    })
    .await?;
    events.assert_dispatched_times::<BookmarkPageChanged>(1);

    let rolled_back: laravel::Result<()> = db::transaction(async |_tx| {
        BookmarkPageChanged {
            bookmark: bookmark.clone(),
        }
        .dispatch()
        .await?;
        Err(laravel::Error::msg("roll back"))
    })
    .await;
    assert!(rolled_back.is_err());
    events.assert_dispatched_times::<BookmarkPageChanged>(1);

    Ok(())
}

#[laravel::test]
async fn deleting_a_bookmark_dispatches_bookmark_deleted_with_its_image_path(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .thumbnail_path(IMAGE)
        .await?;
    let events = event::fake().only::<BookmarkDeleted>();

    app.delete(&format!("/api/bookmarks/{}", bookmark.id))
        .acting_as(&user)
        .header("accept", "application/json")
        .await
        .assert_no_content();

    events.assert_dispatched_where::<BookmarkDeleted>(|event| {
        event.bookmark_id == bookmark.id && event.thumbnail_path.as_deref() == Some(IMAGE)
    });

    Ok(())
}

// The listeners

#[laravel::test]
async fn the_page_listeners_queue_a_screenshot_and_an_analysis(app: Application) -> laravel::Result<()> {
    let queue = queue::fake();
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().await?;

    app.listener(
        queue_screenshot,
        BookmarkPageChanged {
            bookmark: bookmark.clone(),
        },
    )
    .await?;
    app.listener(
        queue_analysis,
        BookmarkPageChanged {
            bookmark: bookmark.clone(),
        },
    )
    .await?;

    queue.assert_pushed::<CaptureScreenshot>();
    queue.assert_pushed::<AnalyzeBookmark>();
    let fresh = Bookmark::query().find_or_fail(bookmark.id).await?;
    assert_eq!(
        (fresh.thumbnail_status.as_str(), fresh.ai_status.as_str()),
        ("pending", "pending")
    );

    Ok(())
}

#[laravel::test]
async fn deleting_a_bookmark_queues_the_image_removal(app: Application) -> laravel::Result<()> {
    let queue = queue::fake();
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .thumbnail_path(IMAGE)
        .await?;

    app.delete(&format!("/api/bookmarks/{}", bookmark.id))
        .acting_as(&user)
        .header("accept", "application/json")
        .await
        .assert_no_content();

    queue.assert_pushed_where::<Queued<DeleteThumbnail>>(|job| job.thumbnail_path.as_deref() == Some(IMAGE));

    Ok(())
}

#[laravel::test]
async fn a_bookmark_without_an_image_queues_nothing(app: Application) -> laravel::Result<()> {
    let queue = queue::fake();
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().await?;

    app.delete(&format!("/api/bookmarks/{}", bookmark.id))
        .acting_as(&user)
        .header("accept", "application/json")
        .await
        .assert_no_content();

    queue.assert_not_pushed::<Queued<DeleteThumbnail>>();

    Ok(())
}

#[laravel::test]
async fn the_queued_listener_deletes_the_image(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    storage::put(IMAGE, b"jpeg".as_slice()).await?;

    app.job(Queued::<DeleteThumbnail>::new(BookmarkDeleted {
        bookmark_id: 1,
        user_id: 1,
        thumbnail_path: Some(IMAGE.to_string()),
    }))
    .await
    .assert_succeeded();

    disk.assert_missing(IMAGE).await;

    Ok(())
}
