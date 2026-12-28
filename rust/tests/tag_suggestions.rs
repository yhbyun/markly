use app::ai::{BookmarkSummarizer, TagSuggester, TagSuggestions};
use app::models::{Bookmark, Tag, User};
use laravel::ai::{Agent, Reply};
use laravel::http::client;
use laravel::testing::prelude::*;

async fn setup() -> laravel::Result<(User, Bookmark, client::HttpFake)> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .url("https://example.com/post")
        .title("Octane 소개")
        .await?;
    let http = client::fake().with(
        "example.com/*",
        client::response()
            .header("content-type", "text/html")
            .body("<main><p>Octane keeps the app in memory.</p></main>"),
    );

    Ok((user, bookmark, http))
}

fn path(bookmark: &Bookmark) -> String {
    format!("/api/bookmarks/{}/tag-suggestions", bookmark.id)
}

fn tags(names: &[&str]) -> TagSuggestions {
    TagSuggestions { tags: names.iter().map(|name| (*name).to_owned()).collect() }
}

/// Puts the user's tag of that name (created if needed) on the bookmark.
async fn tag_on(user: &User, bookmark: &Bookmark, name: &str) -> laravel::Result<()> {
    let tag = match user.tags().filter(Tag::name.eq(name)).first().await? {
        Some(tag) => tag,
        None => Tag::factory().for_(Tag::user, user).create().name(name).await?,
    };
    bookmark.tags().attach(&tag).await?;
    Ok(())
}

/// Gives the user a tag on a fresh bookmark of theirs, so it counts as an existing tag.
async fn tag_used_elsewhere(user: &User, name: &str) -> laravel::Result<()> {
    let other = Bookmark::factory().for_(Bookmark::user, user).create().await?;
    tag_on(user, &other, name).await
}

#[laravel::test]
async fn suggestions_come_back_marked_as_existing_or_new_and_nothing_is_saved(app: Application) -> laravel::Result<()> {
    let (user, bookmark, _http) = setup().await?;
    tag_used_elsewhere(&user, "php").await?;
    let _fake = TagSuggester::fake().reply(tags(&["php", "performance"]));

    app.post(&path(&bookmark))
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "suggestions": [
            { "name": "php", "existing": true },
            { "name": "performance", "existing": false },
        ]}));

    assert!(bookmark.tags().pluck(Tag::name).await?.is_empty());

    Ok(())
}

#[laravel::test]
async fn the_prompt_lists_the_users_tags_and_the_bookmarks_tags(app: Application) -> laravel::Result<()> {
    let (user, bookmark, _http) = setup().await?;
    tag_used_elsewhere(&user, "php").await?;
    tag_used_elsewhere(&user, "php").await?;
    tag_used_elsewhere(&user, "rust").await?;
    tag_on(&user, &bookmark, "laravel").await?;
    let fake = TagSuggester::fake().reply(tags(&[]));

    app.post(&path(&bookmark)).acting_as(&user).json(json!({})).await.assert_ok();

    fake.assert_prompted(|prompt| {
        prompt.text().contains("The user's existing tags: php, laravel, rust")
            && prompt.text().contains("Tags already on this bookmark: laravel")
            && prompt.text().contains("<page>\nOctane keeps the app in memory.\n</page>")
    });

    Ok(())
}

#[laravel::test]
async fn the_reply_is_normalized_and_tags_the_bookmark_has_are_dropped(app: Application) -> laravel::Result<()> {
    let (user, bookmark, _http) = setup().await?;
    tag_on(&user, &bookmark, "laravel").await?;
    let _fake = TagSuggester::fake().reply(tags(&[" PHP ", "Laravel", "php"]));

    app.post(&path(&bookmark))
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_ok()
        .assert_exact_json(json!({ "suggestions": [{ "name": "php", "existing": false }] }));

    Ok(())
}

#[laravel::test]
async fn more_than_three_tags_gets_one_repair_request(app: Application) -> laravel::Result<()> {
    let (user, bookmark, _http) = setup().await?;
    let fake = TagSuggester::fake().script([
        Reply::output(tags(&["a", "b", "c", "d"])),
        Reply::output(tags(&["x", "y", "z"])),
    ]);

    app.post(&path(&bookmark))
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_ok()
        // The second reply is the one used: the first failed `max_items = 3` and was sent back.
        .assert_json(json!({ "suggestions": [{ "name": "x" }, { "name": "y" }, { "name": "z" }] }));

    fake.assert_prompted_times(1);

    Ok(())
}

#[laravel::test]
async fn a_reply_that_stays_invalid_is_a_502(app: Application) -> laravel::Result<()> {
    let (user, bookmark, _http) = setup().await?;
    let _fake = TagSuggester::fake().script([Reply::text("php, laravel"), Reply::text("php, laravel")]);

    app.post(&path(&bookmark))
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_status(502)
        .assert_json(json!({ "message": "AI 태그 추천을 만들지 못했습니다. 잠시 후 다시 시도해주세요" }));

    Ok(())
}

#[laravel::test]
async fn another_users_bookmark_is_not_found(app: Application) -> laravel::Result<()> {
    let (_owner, bookmark, _http) = setup().await?;
    let stranger = User::factory().create().await?;
    let fake = TagSuggester::fake();

    app.post(&path(&bookmark)).acting_as(&stranger).json(json!({})).await.assert_not_found();

    fake.assert_not_prompted();

    Ok(())
}

#[laravel::test]
async fn a_page_without_text_is_not_sent_to_the_model(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().url("https://example.org/empty").await?;
    let _http = client::fake().with(
        "example.org/*",
        client::response().header("content-type", "text/html").body("<body><script>x()</script></body>"),
    );
    let fake = TagSuggester::fake();

    app.post(&path(&bookmark))
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_status(422)
        .assert_json(json!({ "message": "태그를 추천할 본문이 없는 페이지입니다" }));

    fake.assert_not_prompted();

    Ok(())
}

#[laravel::test]
async fn tag_suggestions_have_their_own_rate_limit(app: Application) -> laravel::Result<()> {
    let (user, bookmark, _http) = setup().await?;
    let _tags = TagSuggester::fake().reply_with(|_| tags(&["php"]));
    let _summaries = BookmarkSummarizer::fake().reply("요약");

    for _ in 0..10 {
        app.post(&path(&bookmark)).acting_as(&user).json(json!({})).await.assert_ok();
    }
    app.post(&path(&bookmark)).acting_as(&user).json(json!({})).await.assert_status(429);

    // Summaries count separately.
    app.post(&format!("/api/bookmarks/{}/summary", bookmark.id))
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_ok();

    Ok(())
}
