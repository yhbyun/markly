use app::ai::{BookmarkSummarizer, TagSuggester, TagSuggestions};
use app::jobs::AnalyzeBookmark;
use app::models::{Bookmark, Tag, User};
use laravel::ai::{Agent, Reply};
use laravel::http::client;
use laravel::model::update;
use laravel::queue;
use laravel::testing::prelude::*;

async fn setup() -> laravel::Result<(User, Bookmark, client::HttpFake)> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .url("https://example.com/post")
        .title("Octane 소개")
        .ai_status("pending")
        .await?;
    let http = client::fake().with(
        "example.com/*",
        client::response()
            .header("content-type", "text/html")
            .body("<main><p>Octane keeps the app in memory.</p><script>steal()</script></main>"),
    );

    Ok((user, bookmark, http))
}

fn job(bookmark: &Bookmark) -> AnalyzeBookmark {
    AnalyzeBookmark { bookmark_id: bookmark.id, url: bookmark.url.clone() }
}

async fn reload(bookmark: &Bookmark) -> laravel::Result<Bookmark> {
    Bookmark::query().find_or_fail(bookmark.id).await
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

fn tags(names: &[&str]) -> TagSuggestions {
    TagSuggestions { tags: names.iter().map(|name| (*name).to_owned()).collect() }
}

#[laravel::test]
async fn the_job_stores_a_summary_and_cleaned_tag_suggestions(app: Application) -> laravel::Result<()> {
    let (user, bookmark, _http) = setup().await?;
    let other = Bookmark::factory().for_(Bookmark::user, &user).create().await?;
    tag_on(&user, &other, "php").await?;
    tag_on(&user, &bookmark, "laravel").await?;
    let summarizer = BookmarkSummarizer::fake().reply("Octane은 앱을 메모리에 올려 두고 요청을 처리한다.");
    let suggester = TagSuggester::fake().reply(tags(&[" PHP ", "Laravel", "octane"]));

    app.job(job(&bookmark)).await.assert_succeeded();

    summarizer.assert_prompted(|prompt| {
        prompt.text().contains("<page>\nOctane keeps the app in memory.\n</page>") && !prompt.text().contains("steal()")
    });
    suggester.assert_prompted(|prompt| {
        prompt.text().contains("The user's existing tags: laravel, php")
            && prompt.text().contains("Tags already on this bookmark: laravel")
    });

    let fresh = reload(&bookmark).await?;
    assert_eq!(fresh.summary.as_deref(), Some("Octane은 앱을 메모리에 올려 두고 요청을 처리한다."));
    assert!(fresh.summarized_at.is_some());
    assert_eq!(fresh.ai_status, "ready");
    assert_eq!(fresh.suggested_tags.map(|json| json.0), Some(vec!["php".to_owned(), "octane".to_owned()]));

    Ok(())
}

#[laravel::test]
async fn a_job_for_an_old_url_does_nothing(app: Application) -> laravel::Result<()> {
    let (_user, bookmark, _http) = setup().await?;
    let summarizer = BookmarkSummarizer::fake();

    app.job(AnalyzeBookmark { bookmark_id: bookmark.id, url: "https://example.com/old".into() })
        .await
        .assert_succeeded();

    summarizer.assert_not_prompted();
    assert_eq!(reload(&bookmark).await?.ai_status, "pending");

    Ok(())
}

#[laravel::test]
async fn a_page_that_cannot_be_read_fails_without_calling_the_models(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let _http = client::fake()
        .with("example.org/*", 503)
        .with("example.net/*", client::response().header("content-type", "text/html").body("<body><script>x()</script></body>"));
    let summarizer = BookmarkSummarizer::fake();

    for url in ["https://example.org/down", "http://169.254.169.254/latest/meta-data/", "https://example.net/empty"] {
        let bookmark = Bookmark::factory().for_(Bookmark::user, &user).create().url(url).ai_status("pending").await?;

        app.job(job(&bookmark)).await.assert_succeeded();

        assert_eq!(reload(&bookmark).await?.ai_status, "failed", "{url}");
    }
    summarizer.assert_not_prompted();

    Ok(())
}

#[laravel::test]
async fn a_model_error_fails_the_try_and_leaves_the_bookmark_pending(app: Application) -> laravel::Result<()> {
    let (_user, bookmark, _http) = setup().await?;
    let _summarizer = BookmarkSummarizer::fake().reply("요약");
    // Not JSON twice: the correction message doesn't help, so the agent call returns an error.
    let _suggester = TagSuggester::fake().script([Reply::text("php, laravel"), Reply::text("php, laravel")]);

    // A failed try leaves the bookmark pending: the worker tries again after the backoff, and
    // calls `failed` (which marks it failed, as CaptureScreenshot does) after the last try.
    app.job(job(&bookmark)).await.assert_failed();
    assert_eq!(reload(&bookmark).await?.ai_status, "pending");

    Ok(())
}

#[laravel::test]
async fn a_new_bookmark_queues_an_analysis_of_its_url(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let queue = queue::fake();

    app.post("/api/bookmarks")
        .acting_as(&user)
        .json(json!({ "url": "https://example.com/a", "title": "A" }))
        .await
        .assert_json(json!({ "aiStatus": "pending" }));

    queue.assert_pushed_where::<AnalyzeBookmark>(|job| job.url == "https://example.com/a");

    Ok(())
}

#[laravel::test]
async fn a_changed_url_clears_the_old_results_and_queues_a_new_analysis(app: Application) -> laravel::Result<()> {
    let (user, mut bookmark, _http) = setup().await?;
    update!(bookmark { summary: Some("예전 요약".to_owned()), suggested_tags: Some(&vec!["old".to_owned()]) }).await?;
    let queue = queue::fake();
    let path = format!("/api/bookmarks/{}", bookmark.id);

    app.patch(&path).acting_as(&user).json(json!({ "title": "Renamed" })).await.assert_ok();
    queue.assert_not_pushed::<AnalyzeBookmark>();

    app.patch(&path)
        .acting_as(&user)
        .json(json!({ "url": "https://example.org/other" }))
        .await
        .assert_ok()
        .assert_json(json!({ "summary": null, "suggestedTags": [], "aiStatus": "pending" }));
    queue.assert_pushed_where::<AnalyzeBookmark>(|job| job.url == "https://example.org/other");

    Ok(())
}

#[laravel::test]
async fn analyze_again_answers_202_and_keeps_the_old_summary(app: Application) -> laravel::Result<()> {
    let (user, mut bookmark, _http) = setup().await?;
    update!(bookmark { summary: Some("예전 요약".to_owned()), ai_status: "ready" }).await?;
    let queue = queue::fake();

    app.post(&format!("/api/bookmarks/{}/analysis", bookmark.id))
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_status(202)
        .assert_json(json!({ "aiStatus": "pending", "summary": "예전 요약" }));

    queue.assert_pushed_times::<AnalyzeBookmark>(1);

    Ok(())
}

#[laravel::test]
async fn another_users_bookmark_cannot_be_analyzed(app: Application) -> laravel::Result<()> {
    let (_owner, bookmark, _http) = setup().await?;
    let stranger = User::factory().create().await?;
    let queue = queue::fake();

    app.post(&format!("/api/bookmarks/{}/analysis", bookmark.id))
        .acting_as(&stranger)
        .json(json!({}))
        .await
        .assert_not_found();

    queue.assert_nothing_pushed();

    Ok(())
}

#[laravel::test]
async fn analyses_are_rate_limited_per_user(app: Application) -> laravel::Result<()> {
    let (user, bookmark, _http) = setup().await?;
    let _queue = queue::fake();
    let path = format!("/api/bookmarks/{}/analysis", bookmark.id);

    for _ in 0..10 {
        app.post(&path).acting_as(&user).json(json!({})).await.assert_status(202);
    }
    app.post(&path).acting_as(&user).json(json!({})).await.assert_status(429);

    Ok(())
}

#[laravel::test]
async fn a_suggestion_the_user_added_as_a_tag_is_no_longer_listed(app: Application) -> laravel::Result<()> {
    let (user, mut bookmark, _http) = setup().await?;
    update!(bookmark { suggested_tags: Some(&vec!["php".to_owned(), "octane".to_owned()]) }).await?;

    app.patch(&format!("/api/bookmarks/{}", bookmark.id))
        .acting_as(&user)
        .json(json!({ "tags": ["php"] }))
        .await
        .assert_ok()
        .assert_json(json!({ "suggestedTags": ["octane"] }));

    Ok(())
}

#[laravel::test]
async fn dismissing_clears_the_suggestions(app: Application) -> laravel::Result<()> {
    let (user, mut bookmark, _http) = setup().await?;
    update!(bookmark { suggested_tags: Some(&vec!["php".to_owned()]) }).await?;

    app.delete(&format!("/api/bookmarks/{}/suggested-tags", bookmark.id))
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_ok()
        .assert_json(json!({ "suggestedTags": [] }));

    assert!(reload(&bookmark).await?.suggested_tags.is_none());

    Ok(())
}
