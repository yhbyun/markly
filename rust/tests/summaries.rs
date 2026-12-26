use app::ai::BookmarkSummarizer;
use app::models::{Bookmark, User};
use app::support::page_text::{self, MAX_CHARS};
use laravel::ai::Agent;
use laravel::http::client;
use laravel::testing::prelude::*;

async fn setup() -> laravel::Result<(User, Bookmark)> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .url("https://example.com/post")
        .title("Octane 소개")
        .await?;

    Ok((user, bookmark))
}

#[test]
fn scripts_styles_and_page_chrome_are_dropped() {
    let html = "<html><head><title>T</title><style>p{}</style></head><body>\
        <header>Site menu</header><nav>Home About</nav>\
        <p>First   paragraph.</p><script>alert(1)</script><p>Second</p>\
        <footer>Copyright</footer></body></html>";

    assert_eq!(page_text::extract(html), "First paragraph. Second");
}

#[test]
fn main_is_preferred_over_the_rest_of_the_body() {
    let html = "<body><aside>Related links</aside><main><h1>Post</h1><p>Body text.</p></main></body>";

    assert_eq!(page_text::extract(html), "Post Body text.");
}

#[test]
fn long_pages_are_cut() {
    let text = page_text::extract(&format!("<p>{}</p>", "가".repeat(MAX_CHARS + 100)));

    assert_eq!(text.chars().count(), MAX_CHARS);
}

#[laravel::test]
async fn the_page_text_is_summarized_and_stored(app: Application) -> laravel::Result<()> {
    let (user, bookmark) = setup().await?;
    let _http = client::fake().with(
        "example.com/*",
        client::response()
            .header("content-type", "text/html")
            .body("<main><p>Octane keeps the app in memory.</p><script>steal()</script></main>"),
    );
    let fake = BookmarkSummarizer::fake().reply("Octane은 앱을 메모리에 올려 두고 요청을 처리한다.");

    app.post(&format!("/api/bookmarks/{}/summary", bookmark.id))
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_ok()
        .assert_json(json!({ "summary": "Octane은 앱을 메모리에 올려 두고 요청을 처리한다." }));

    fake.assert_prompted(|prompt| {
        prompt.text().contains("Title: Octane 소개")
            && prompt.text().contains("<page>\nOctane keeps the app in memory.\n</page>")
            && !prompt.text().contains("steal()")
    });

    let stored = Bookmark::query().find_or_fail(bookmark.id).await?;
    assert_eq!(stored.summary.as_deref(), Some("Octane은 앱을 메모리에 올려 두고 요청을 처리한다."));
    assert!(stored.summarized_at.is_some());

    Ok(())
}

#[laravel::test]
async fn another_users_bookmark_is_not_found(app: Application) -> laravel::Result<()> {
    let (_, bookmark) = setup().await?;
    let fake = BookmarkSummarizer::fake();

    app.post(&format!("/api/bookmarks/{}/summary", bookmark.id))
        .acting_as(&User::factory().create().await?)
        .json(json!({}))
        .await
        .assert_not_found();

    fake.assert_not_prompted();

    Ok(())
}

#[laravel::test]
async fn a_page_without_text_is_not_sent_to_the_model(app: Application) -> laravel::Result<()> {
    let (user, bookmark) = setup().await?;
    let _http = client::fake().with(
        "example.com/*",
        client::response().header("content-type", "text/html").body("<body><script>x()</script></body>"),
    );
    let fake = BookmarkSummarizer::fake();

    app.post(&format!("/api/bookmarks/{}/summary", bookmark.id))
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_status(422)
        .assert_json(json!({ "message": "요약할 본문이 없는 페이지입니다" }));

    fake.assert_not_prompted();

    Ok(())
}

#[laravel::test]
async fn a_page_that_cannot_be_fetched_is_a_400(app: Application) -> laravel::Result<()> {
    let (user, bookmark) = setup().await?;
    let _http = client::fake().with("example.com/*", 404);
    let fake = BookmarkSummarizer::fake();

    app.post(&format!("/api/bookmarks/{}/summary", bookmark.id))
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_status(400)
        .assert_json(json!({ "message": "페이지를 가져오지 못했습니다" }));

    fake.assert_not_prompted();

    Ok(())
}

#[laravel::test]
async fn a_bookmark_pointing_at_an_internal_address_is_refused(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .url("http://169.254.169.254/latest/meta-data/")
        .await?;
    let fake = BookmarkSummarizer::fake();

    app.post(&format!("/api/bookmarks/{}/summary", bookmark.id))
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_status(400)
        .assert_json(json!({ "message": "허용되지 않는 URL입니다" }));

    fake.assert_not_prompted();

    Ok(())
}

#[laravel::test]
async fn changing_the_url_clears_the_old_summary(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .url("https://example.com/post")
        .summary(Some("예전 요약".to_owned()))
        .summarized_at(Some(laravel::now()))
        .await?;

    app.patch(&format!("/api/bookmarks/{}", bookmark.id))
        .acting_as(&user)
        .json(json!({ "url": "https://example.org/other" }))
        .await
        .assert_ok()
        .assert_json(json!({ "summary": null, "summarizedAt": null }));

    Ok(())
}

#[laravel::test]
async fn summaries_are_rate_limited_per_user(app: Application) -> laravel::Result<()> {
    let (user, bookmark) = setup().await?;
    let _http = client::fake().with(
        "example.com/*",
        client::response().header("content-type", "text/html").body("<p>Text</p>"),
    );
    let _fake = BookmarkSummarizer::fake().reply("요약");

    for _ in 0..10 {
        app.post(&format!("/api/bookmarks/{}/summary", bookmark.id)).acting_as(&user).json(json!({})).await.assert_ok();
    }

    app.post(&format!("/api/bookmarks/{}/summary", bookmark.id))
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_status(429);

    Ok(())
}
