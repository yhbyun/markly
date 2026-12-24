use app::models::{Bookmark, Tag, User};
use laravel::db;
use laravel::model::create;
use laravel::testing::prelude::*;

#[laravel::test]
async fn a_bookmark_belongs_to_many_tags_and_back(_app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().await?;
    let tags = Tag::factory().for_(Tag::user, &user).count(2).create().await?;

    bookmark.tags().attach(&tags).await?;

    assert_eq!(bookmark.tags().get().await?.len(), 2);
    let back = tags[0].bookmarks().get().await?;
    assert_eq!(back.len(), 1);
    assert_eq!(back[0].id, bookmark.id);

    Ok(())
}

#[laravel::test]
async fn tag_names_are_unique_per_user(_app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let other = User::factory().create().await?;
    create!(Tag { user: &user, name: "php" }).await?;
    create!(Tag { user: &other, name: "php" }).await?;

    let error = create!(Tag { user: &user, name: "php" }).await.unwrap_err();

    assert!(db::is_unique_violation(&error));
    Ok(())
}

#[laravel::test]
async fn deleting_a_user_deletes_their_bookmarks_tags_and_links(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().await?;
    let tag = Tag::factory().for_(Tag::user, &user).create().await?;
    bookmark.tags().attach(&tag).await?;

    user.delete().await?;

    app.assert_database_count("bookmarks", 0).await;
    app.assert_database_count("tags", 0).await;
    app.assert_database_count("bookmark_tag", 0).await;
    Ok(())
}
