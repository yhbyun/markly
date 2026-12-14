use app::models::{Bookmark, Tag, User};
use laravel::testing::prelude::*;

#[laravel::test]
async fn guests_get_401_from_the_api(app: Application) {
    app.get("/api/bookmarks").header("accept", "application/json").await.assert_unauthorized();
}

#[laravel::test]
async fn creating_a_bookmark_returns_the_frontend_shape(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.post("/api/bookmarks")
        .acting_as(&user)
        .json(json!({
            "url": "https://laravel.com/docs",
            "title": "Laravel docs",
            "faviconUrl": "https://laravel.com/favicon.ico",
            "tags": [" PHP ", "laravel", "php", ""],
            "isFavorite": true,
        }))
        .await
        .assert_created()
        .assert_json(json!({
            "url": "https://laravel.com/docs",
            "title": "Laravel docs",
            "faviconUrl": "https://laravel.com/favicon.ico",
            "tags": ["php", "laravel"],
            "isFavorite": true,
            "isPublic": false,
            "shareUrl": null,
            "thumbnailStatus": "pending",
            "thumbnailUrl": null,
            "description": null,
        }))
        .assert_json_structure(json!(["id", "createdAt", "updatedAt"]));

    Ok(())
}

#[laravel::test]
async fn a_missing_title_falls_back_to_the_url(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.post("/api/bookmarks")
        .acting_as(&user)
        .json(json!({ "url": "https://example.com/a" }))
        .await
        .assert_created()
        .assert_json(json!({ "title": "https://example.com/a", "tags": [] }));

    Ok(())
}

#[laravel::test]
async fn validation_messages_are_korean(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let tags: Vec<String> = (0..11).map(|i| format!("tag{i}")).collect();

    app.post("/api/bookmarks")
        .acting_as(&user)
        .json(json!({ "url": "ftp://example.com" }))
        .await
        .assert_status(422)
        .assert_invalid_messages(&[("url", "http(s) URL을 입력해주세요")]);
    app.post("/api/bookmarks")
        .acting_as(&user)
        .json(json!({ "url": "https://example.com", "tags": tags }))
        .await
        .assert_status(422)
        .assert_invalid_messages(&[("tags", "태그는 최대 10개까지 추가할 수 있습니다")]);

    Ok(())
}

#[laravel::test]
async fn listing_is_newest_first_and_filters_by_tag_and_favorite(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let old = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .created_at(laravel::now() - 1.days())
        .await?;
    let fresh = Bookmark::factory().for_(Bookmark::user, &user).favorite().create().await?;
    Bookmark::factory().create().await?; // someone else's
    let tag = Tag::factory().for_(Tag::user, &user).create().name("php").await?;
    old.tags().attach(&tag).await?;

    app.get("/api/bookmarks")
        .acting_as(&user)
        .await
        .assert_json(json!({ "total": 2, "items": [{ "id": fresh.id }, { "id": old.id }] }));
    app.get("/api/bookmarks?tag=PHP")
        .acting_as(&user)
        .await
        .assert_json(json!({ "total": 1, "items": [{ "id": old.id }] }));
    app.get("/api/bookmarks?favorite=1")
        .acting_as(&user)
        .await
        .assert_json(json!({ "total": 1, "items": [{ "id": fresh.id }] }));

    Ok(())
}

#[laravel::test]
async fn updating_changes_only_the_fields_sent(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .title("Old")
        .description("Keep me")
        .await?;
    let path = format!("/api/bookmarks/{}", bookmark.id);

    app.patch(&path)
        .acting_as(&user)
        .json(json!({ "title": "New", "tags": ["go"] }))
        .await
        .assert_ok()
        .assert_json(json!({ "title": "New", "description": "Keep me", "tags": ["go"] }));
    app.patch(&path)
        .acting_as(&user)
        .json(json!({ "description": null }))
        .await
        .assert_json(json!({ "title": "New", "description": null, "tags": ["go"] }));
    app.patch(&path)
        .acting_as(&user)
        .json(json!({ "title": "" }))
        .await
        .assert_invalid_messages(&[("title", "제목을 입력해주세요")]);

    Ok(())
}

#[laravel::test]
async fn tags_nobody_uses_any_more_are_deleted(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().await?;
    let path = format!("/api/bookmarks/{}", bookmark.id);

    app.patch(&path).acting_as(&user).json(json!({ "tags": ["a", "b"] })).await.assert_ok();
    app.patch(&path).acting_as(&user).json(json!({ "tags": ["b"] })).await.assert_ok();
    app.assert_database_count("tags", 1).await;

    app.delete(&path).acting_as(&user).header("accept", "application/json").await.assert_no_content();
    app.assert_database_count("tags", 0).await;

    Ok(())
}

#[laravel::test]
async fn favorite_toggles(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().await?;
    let path = format!("/api/bookmarks/{}/favorite", bookmark.id);

    app.post(&path).acting_as(&user).json(json!({})).await.assert_json(json!({ "isFavorite": true }));
    app.post(&path).acting_as(&user).json(json!({})).await.assert_json(json!({ "isFavorite": false }));

    Ok(())
}

#[laravel::test]
async fn someone_elses_bookmark_looks_like_a_missing_one(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let theirs = Bookmark::factory().create().await?;
    let path = format!("/api/bookmarks/{}", theirs.id);

    for missing in [path.as_str(), "/api/bookmarks/999999"] {
        app.get(missing)
            .acting_as(&user)
            .header("accept", "application/json")
            .await
            .assert_not_found()
            .assert_json(json!({ "message": "북마크를 찾을 수 없습니다" }));
    }
    app.patch(&path)
        .acting_as(&user)
        .json(json!({ "title": "Mine now" }))
        .await
        .assert_not_found();
    app.delete(&path)
        .acting_as(&user)
        .header("accept", "application/json")
        .await
        .assert_not_found();
    app.assert_database_count("bookmarks", 1).await;

    Ok(())
}

#[laravel::test]
async fn tags_come_with_counts_most_used_first(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmarks = Bookmark::factory().for_(Bookmark::user, &user).count(2).create().await?;

    app.patch(&format!("/api/bookmarks/{}", bookmarks[0].id))
        .acting_as(&user)
        .json(json!({ "tags": ["php", "go"] }))
        .await
        .assert_ok();
    app.patch(&format!("/api/bookmarks/{}", bookmarks[1].id))
        .acting_as(&user)
        .json(json!({ "tags": ["php"] }))
        .await
        .assert_ok();

    app.get("/api/tags")
        .acting_as(&user)
        .await
        .assert_exact_json(json!([{ "name": "php", "count": 2 }, { "name": "go", "count": 1 }]));

    Ok(())
}
