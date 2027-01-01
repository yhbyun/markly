use app::models::{Bookmark, User};
use laravel::testing::prelude::*;

fn ids(page: &serde_json::Value) -> Vec<u64> {
    page["items"].as_array().unwrap().iter().map(|item| item["id"].as_u64().unwrap()).collect()
}

fn escape(cursor: &str) -> String {
    cursor.replace('%', "%25").replace('+', "%2B").replace('/', "%2F").replace('=', "%3D")
}

#[laravel::test]
async fn pages_follow_the_cursor_and_ignore_deletes_in_between(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let now = laravel::now();
    let bookmarks = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .state(move |bookmark, _| bookmark.created_at(now.clone()))
        .count(5)
        .create()
        .await?;
    // Same created_at for all: the id decides...
    let mut newest_first: Vec<u64> = bookmarks.iter().map(|b| b.id).collect();
    newest_first.sort_by(|a, b| b.cmp(a));

    let first = app.get("/api/bookmarks?limit=2").acting_as(&user).await.assert_json(json!({ "total": 5 })).json();
    assert_eq!(ids(&first), newest_first[..2]);

    // Deleting a loaded item would shift an offset by one; a cursor doesn't move...
    app.delete(&format!("/api/bookmarks/{}", newest_first[0]))
        .acting_as(&user)
        .header("accept", "application/json")
        .await
        .assert_no_content();

    let cursor = first["nextCursor"].as_str().unwrap();
    let second = app.get(&format!("/api/bookmarks?limit=2&cursor={}", escape(cursor))).acting_as(&user).await.json();
    assert_eq!(ids(&second), newest_first[2..4]);

    let cursor = second["nextCursor"].as_str().unwrap();
    let last = app.get(&format!("/api/bookmarks?limit=2&cursor={}", escape(cursor))).acting_as(&user).await.json();
    assert_eq!(ids(&last), newest_first[4..]);
    assert!(last["nextCursor"].is_null());

    Ok(())
}

#[laravel::test]
async fn search_matches_title_description_and_url_literally(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let mine = || Bookmark::factory().for_(Bookmark::user, &user);
    let title = mine().create().title("Eloquent tips").url("https://a.example.com").await?;
    let description = mine()
        .create()
        .title("x")
        .description("about ELOQUENT")
        .url("https://b.example.com")
        .await?;
    let by_url = mine().create().title("y").url("https://eloquent.example.com").await?;
    let percent = mine().create().title("100% coverage").url("https://c.example.com").await?;
    mine().create().title("100 coverage").url("https://d.example.com").await?;
    Bookmark::factory().create().title("Eloquent elsewhere").await?; // someone else's

    let search = async |q: &str| {
        let q = q.replace('%', "%25").replace(' ', "%20");
        let mut found = ids(&app.get(&format!("/api/bookmarks?q={q}")).acting_as(&user).await.json());
        found.sort();
        found
    };

    assert_eq!(search("eloquent").await, vec![title.id, description.id, by_url.id]);
    assert_eq!(search("100%").await, vec![percent.id]);
    assert_eq!(search("  ").await.len(), 5);

    Ok(())
}

#[laravel::test]
async fn a_limit_out_of_range_falls_back_to_the_default(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    Bookmark::factory().for_(Bookmark::user, &user).count(30).create().await?;

    let page = app.get("/api/bookmarks?limit=1000").acting_as(&user).await.assert_ok().json();
    assert_eq!(ids(&page).len(), 24);
    assert!(page["nextCursor"].is_string());

    Ok(())
}

// The search engine in tests is "database" (src/testing.rs): it searches the test database, so no
// Meilisearch is needed here. Typo tolerance and ranking only show up on the real engine.

#[laravel::test]
async fn search_reads_the_summary_too(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .title("x")
        .summary("How Octane keeps the app in memory")
        .await?;

    let page = app.get("/api/bookmarks?q=octane").acting_as(&user).await.assert_json(json!({ "total": 1 })).json();
    assert_eq!(ids(&page), vec![bookmark.id]);

    Ok(())
}

#[laravel::test]
async fn search_pages_go_by_page_number(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    Bookmark::factory().for_(Bookmark::user, &user).state(|b, _| b.title("Queues")).count(3).create().await?;

    let first = app
        .get("/api/bookmarks?q=queues&limit=2")
        .acting_as(&user)
        .await
        .assert_json(json!({ "total": 3, "nextCursor": "2" }))
        .json();
    let second = app
        .get("/api/bookmarks?q=queues&limit=2&cursor=2")
        .acting_as(&user)
        .await
        .assert_json(json!({ "nextCursor": null }))
        .json();
    assert_eq!((ids(&first).len(), ids(&second).len()), (2, 1));

    let mut seen = [ids(&first), ids(&second)].concat();
    seen.sort();
    seen.dedup();
    assert_eq!(seen.len(), 3, "pages repeat a bookmark");

    Ok(())
}

#[laravel::test]
async fn search_keeps_the_tag_and_favorite_filters(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let mine = || Bookmark::factory().for_(Bookmark::user, &user);
    let tagged = mine().create().title("Horizon").await?;
    let favorite = mine().create().title("Horizon").is_favorite(true).await?;
    app.patch(&format!("/api/bookmarks/{}", tagged.id))
        .acting_as(&user)
        .json(json!({ "tags": ["queue"] }))
        .await
        .assert_ok();

    let with_tag = app
        .get("/api/bookmarks?q=horizon&tag=QUEUE")
        .acting_as(&user)
        .await
        .assert_json(json!({ "total": 1, "items": [{ "tags": ["queue"] }] }))
        .json();
    assert_eq!(ids(&with_tag), vec![tagged.id]);

    let favorites = app.get("/api/bookmarks?q=horizon&favorite=1").acting_as(&user).await.assert_json(json!({ "total": 1 })).json();
    assert_eq!(ids(&favorites), vec![favorite.id]);

    app.get("/api/bookmarks?q=horizon&tag=nothing").acting_as(&user).await.assert_json(json!({ "total": 0 }));

    Ok(())
}

#[laravel::test]
async fn search_never_finds_someone_elses_bookmarks(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    Bookmark::factory().create().title("Reverb").await?;
    let mine = Bookmark::factory().for_(Bookmark::user, &user).create().title("Reverb").await?;

    let page = app.get("/api/bookmarks?q=reverb").acting_as(&user).await.assert_json(json!({ "total": 1 })).json();
    assert_eq!(ids(&page), vec![mine.id]);

    Ok(())
}
