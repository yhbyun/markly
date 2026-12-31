use app::events::{BookmarkDeleted, BookmarkSaved};
use app::models::{Bookmark, User};
use laravel::broadcast;
use laravel::db;
use laravel::testing::prelude::*;
use serde_json::json;

// Channel authorization. Only a Reverb connection signs subscriptions, so these tests use one.

fn app_with_reverb() -> Application {
    app::testing::configure()
        .with_envs([
            ("BROADCAST_CONNECTION", "reverb"),
            ("REVERB_APP_ID", "test-app"),
            ("REVERB_APP_KEY", "test-key"),
            ("REVERB_APP_SECRET", "test-secret"),
        ])
        .create()
}

fn auth_form(user_id: u64) -> serde_json::Value {
    json!({ "socket_id": "1234.5678", "channel_name": format!("private-users.{user_id}") })
}

#[laravel::test(app = app_with_reverb)]
async fn a_user_may_listen_on_their_own_channel(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.post("/broadcasting/auth").acting_as(&user).form(auth_form(user.id)).await.assert_ok();

    Ok(())
}

#[laravel::test(app = app_with_reverb)]
async fn a_user_may_not_listen_on_someone_elses_channel(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let other = User::factory().create().await?;

    app.post("/broadcasting/auth").acting_as(&user).form(auth_form(other.id)).await.assert_forbidden();

    Ok(())
}

#[laravel::test(app = app_with_reverb)]
async fn a_guest_may_not_listen_on_any_user_channel(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.post("/broadcasting/auth").form(auth_form(user.id)).await.assert_forbidden();

    Ok(())
}

// What the events send

#[laravel::test]
async fn the_events_go_to_the_owners_channel_with_the_bookmark_id_only(_app: Application) -> laravel::Result<()> {
    let broadcasts = broadcast::fake();

    BookmarkSaved { bookmark_id: 7, user_id: 3 }.dispatch().await?;
    BookmarkDeleted { bookmark_id: 7, user_id: 3, thumbnail_path: Some("thumbnails/abc.jpg".to_owned()) }
        .dispatch()
        .await?;

    for name in ["BookmarkSaved", "BookmarkDeleted"] {
        let records = broadcasts.broadcast_named(name);
        assert_eq!(records.len(), 1, "{name}");
        assert_eq!(records[0].channels, ["private-users.3"]);
        assert_eq!(records[0].payload, json!({ "id": 7 }));
    }

    Ok(())
}

// Which requests broadcast, and to whom

#[laravel::test]
async fn adding_a_bookmark_tells_the_other_tabs_but_not_the_one_that_added_it(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let broadcasts = broadcast::fake();

    let saved = app
        .post("/api/bookmarks")
        .acting_as(&user)
        .header("X-Socket-ID", "1234.5678")
        .json(json!({ "url": "https://example.com/a", "title": "A" }))
        .await
        .assert_created()
        .json();
    let id = saved["id"].as_u64().unwrap();

    broadcasts.assert_broadcasted_where::<BookmarkSaved>(|b| {
        b.payload == json!({ "id": id })
            && b.channels == [format!("private-users.{}", user.id)]
            && b.socket.as_deref() == Some("1234.5678")
    });

    Ok(())
}

#[laravel::test]
async fn editing_starring_and_dismissing_suggestions_broadcast_bookmark_saved(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().await?;
    let broadcasts = broadcast::fake();
    let path = format!("/api/bookmarks/{}", bookmark.id);

    app.patch(&path).acting_as(&user).json(json!({ "title": "Renamed" })).await.assert_ok();
    app.post(&format!("{path}/favorite")).acting_as(&user).json(json!({})).await.assert_ok();
    app.delete(&format!("{path}/suggested-tags")).acting_as(&user).await.assert_ok();

    broadcasts.assert_broadcasted_times::<BookmarkSaved>(3);

    Ok(())
}

#[laravel::test]
async fn deleting_a_bookmark_broadcasts_bookmark_deleted_to_the_other_tabs(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().await?;
    let broadcasts = broadcast::fake();

    app.delete(&format!("/api/bookmarks/{}", bookmark.id))
        .acting_as(&user)
        .header("X-Socket-ID", "1234.5678")
        .await
        .assert_no_content();

    broadcasts.assert_broadcasted_where::<BookmarkDeleted>(|b| {
        b.payload == json!({ "id": bookmark.id }) && b.socket.as_deref() == Some("1234.5678")
    });

    Ok(())
}

#[laravel::test]
async fn without_a_socket_id_every_tab_hears_about_the_change(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let broadcasts = broadcast::fake();

    app.post("/api/bookmarks")
        .acting_as(&user)
        .json(json!({ "url": "https://example.com/a", "title": "A" }))
        .await
        .assert_created();

    broadcasts.assert_broadcasted_where::<BookmarkSaved>(|b| b.socket.is_none());

    Ok(())
}

#[laravel::test]
async fn a_malformed_socket_id_fails_the_request_and_saves_nothing(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let broadcasts = broadcast::fake();

    app.post("/api/bookmarks")
        .acting_as(&user)
        .header("X-Socket-ID", "not-a-socket")
        .json(json!({ "url": "https://example.com/a", "title": "A" }))
        .await
        .assert_status(400);

    broadcasts.assert_nothing_broadcasted();
    assert_eq!(Bookmark::query().count().await?, 0);

    Ok(())
}

#[laravel::test]
async fn a_request_that_fails_changes_nothing_and_broadcasts_nothing(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let other = Bookmark::factory().create().await?;
    let broadcasts = broadcast::fake();

    app.patch(&format!("/api/bookmarks/{}", other.id))
        .acting_as(&user)
        .json(json!({ "title": "Mine now" }))
        .await
        .assert_not_found();

    broadcasts.assert_nothing_broadcasted();

    Ok(())
}

#[laravel::test]
async fn a_rolled_back_save_broadcasts_nothing(_app: Application) -> laravel::Result<()> {
    let broadcasts = broadcast::fake();

    let rolled_back: laravel::Result<()> = db::transaction(async |_tx| {
        BookmarkSaved { bookmark_id: 1, user_id: 1 }.dispatch().await?;
        Err(laravel::Error::msg("roll back"))
    })
    .await;

    assert!(rolled_back.is_err());
    broadcasts.assert_nothing_broadcasted();

    Ok(())
}
