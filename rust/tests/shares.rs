use app::models::{Bookmark, User};
use laravel::db;
use laravel::storage;
use laravel::testing::prelude::*;

#[laravel::test]
async fn a_public_bookmark_is_visible_to_anyone_with_the_link(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().name("Owner").await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().title("Shared").await?;

    let shared = app
        .patch(&format!("/api/bookmarks/{}", bookmark.id))
        .acting_as(&user)
        .json(json!({ "isPublic": true }))
        .await
        .assert_json(json!({ "isPublic": true }))
        .json();
    let share_url = shared["shareUrl"].as_str().unwrap().to_owned();
    assert_eq!(share_url.len(), "/s/".len() + 22);

    app.get(&share_url)
        .await
        .assert_ok()
        .assert_inertia()
        .component("SharedBookmark")
        .equals("bookmark.title", "Shared")
        .equals("owner.name", "Owner")
        .missing("bookmark.id")
        .missing("bookmark.isFavorite")
        .missing("bookmark.shareUrl");

    Ok(())
}

#[laravel::test]
async fn making_it_private_kills_the_link_and_the_screenshot_url(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let user = User::factory().create().await?;
    let old = "thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg";
    storage::put(old, "jpeg").await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().thumbnail_path(old).await?;
    let path = format!("/api/bookmarks/{}", bookmark.id);

    let shared = app.patch(&path).acting_as(&user).json(json!({ "isPublic": true })).await.json();
    let private = app.patch(&path).acting_as(&user).json(json!({ "isPublic": false })).await.json();

    assert!(private["shareUrl"].is_null());
    app.get(shared["shareUrl"].as_str().unwrap()).await.assert_not_found();
    let renamed = private["thumbnailUrl"].as_str().unwrap().trim_start_matches('/').to_owned();
    assert_ne!(renamed, old);
    disk.assert_missing(old).await;
    disk.assert_exists(&renamed).await;

    Ok(())
}

#[laravel::test]
async fn sharing_again_gives_a_new_link_and_saving_again_keeps_it(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().await?;
    let path = format!("/api/bookmarks/{}", bookmark.id);
    let share = async |public: bool| {
        app.patch(&path).acting_as(&user).json(json!({ "isPublic": public })).await.json()["shareUrl"].clone()
    };

    let first = share(true).await;
    assert_eq!(share(true).await, first);
    share(false).await;
    let second = share(true).await;

    assert!(second.is_string());
    assert_ne!(second, first);

    Ok(())
}

#[laravel::test]
async fn new_bookmarks_are_private(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.post("/api/bookmarks")
        .acting_as(&user)
        .json(json!({ "url": "https://example.com", "title": "x", "isPublic": true }))
        .await
        .assert_json(json!({ "isPublic": false, "shareUrl": null }));

    Ok(())
}

#[laravel::test]
async fn unknown_tokens_get_the_error_page(app: Application) {
    app.get("/s/nope").await.assert_not_found().assert_inertia().component("Error").equals("error.status", 404);
}

#[laravel::test]
async fn a_rolled_back_change_keeps_the_screenshot_the_row_points_at(_app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let old = "thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg";
    storage::put(old, "jpeg").await?;
    let mut bookmark = Bookmark::factory().create().thumbnail_path(old).await?;
    bookmark.set_public(true).await?;

    let result: laravel::Result<()> = db::transaction(async |_| {
        bookmark.set_public(false).await?;
        Err(laravel::Error::msg("a later step failed"))
    })
    .await;

    assert!(result.is_err());
    let fresh = Bookmark::find_or_fail(bookmark.id).await?;
    assert!(fresh.is_public);
    assert_eq!(fresh.thumbnail_path.as_deref(), Some(old));
    disk.assert_exists(old).await;

    Ok(())
}
