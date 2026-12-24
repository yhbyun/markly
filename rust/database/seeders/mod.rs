use laravel::db::seeder;
use laravel::model::create;

use crate::models::{Bookmark, Tag, User};

#[seeder(default, without_events)]
pub async fn database() -> laravel::Result<()> {
    let user = create!(User::factory() {
        name: "Test User",
        email: "test@example.com",
    })
    .await?;

    let mut tags = Vec::new();
    for name in ["laravel", "php", "rust", "go"] {
        tags.push(create!(Tag { user: &user, name }).await?);
    }

    for (i, (url, title, favorite)) in [
        ("https://laravel.com/docs", "Laravel docs", false),
        ("https://laravel.com/rust/docs", "Laravel for Rust docs", false),
        ("https://laravel.com/go/docs", "Laravel for Go docs", true),
    ]
    .into_iter()
    .enumerate()
    {
        let bookmark = create!(Bookmark { user: &user, url, title, is_favorite: favorite }).await?;
        bookmark.tags().attach([&tags[0], &tags[i + 1]]).await?;
    }

    Ok(())
}
