use std::time::Duration;

use app::ai::{BookmarkAssistant, BookmarkSummarizer, TagSuggester, TagSuggestions};
use app::jobs::AnalyzeBookmark;
use app::models::{AiUsage, Bookmark, User};
use app::support::ai_budget;
use laravel::ai::{Agent, Reply, Usage};
use laravel::http::client;
use laravel::model::create;
use laravel::queue;
use laravel::testing::prelude::*;

/// Each user may spend 10,000 tokens a day.
fn budgeted() -> Application {
    app::testing::configure().with_env("AI_TOKENS_PER_DAY", "10000").create()
}

fn usage(input_tokens: u64, output_tokens: u64) -> Usage {
    Usage { input_tokens, output_tokens, ..Usage::default() }
}

/// Records tokens the user spent `hours_ago` hours ago.
async fn spent(user: &User, tokens: u64, hours_ago: u64) -> laravel::Result<()> {
    create!(AiUsage {
        user_id: user.id,
        feature: "ask".to_owned(),
        model: None::<String>,
        input_tokens: tokens,
        output_tokens: 0,
        created_at: laravel::now() - Duration::from_secs(hours_ago * 60 * 60),
    })
    .await?;
    Ok(())
}

async fn rows(user: &User) -> laravel::Result<Vec<(String, Option<String>, u64, u64)>> {
    let rows = AiUsage::query().filter(AiUsage::user_id.eq(user.id)).order_by(AiUsage::id).get().await?;
    Ok(rows.into_iter().map(|r| (r.feature, r.model, r.input_tokens, r.output_tokens)).collect())
}

async fn analysis_bookmark(user: &User) -> laravel::Result<(Bookmark, client::HttpFake)> {
    let bookmark = Bookmark::factory()
        .for_(Bookmark::user, user)
        .create()
        .url("https://example.com/post")
        .ai_status("pending")
        .await?;
    let http = client::fake().with(
        "example.com/*",
        client::response().header("content-type", "text/html").body("<main><p>Octane keeps the app in memory.</p></main>"),
    );
    Ok((bookmark, http))
}

fn job(bookmark: &Bookmark) -> AnalyzeBookmark {
    AnalyzeBookmark { bookmark_id: bookmark.id, url: bookmark.url.clone() }
}

// Recording

#[laravel::test(app = budgeted)]
async fn a_question_records_the_tokens_of_every_step(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let _fake = BookmarkAssistant::fake().script([
        Reply::call("search_bookmarks", json!({ "query": "octane" })).with_usage(usage(1_000, 50)),
        Reply::text("없어요.").with_usage(usage(1_200, 80)),
    ]);

    app.post("/api/ask").acting_as(&user).json(json!({ "question": "Octane?" })).await.assert_ok();

    let rows = rows(&user).await?;
    assert_eq!(rows.len(), 1, "{rows:?}");
    let (feature, model, input, output) = &rows[0];
    assert_eq!((feature.as_str(), *input, *output), ("ask", 2_200, 130));
    assert!(model.as_deref().is_some_and(|m| !m.is_empty()), "{model:?}");
    Ok(())
}

#[laravel::test(app = budgeted)]
async fn a_streamed_question_records_its_tokens(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let _fake = BookmarkAssistant::fake().script([Reply::text("스트림 답이에요.").with_usage(usage(900, 40))]);

    let response = app
        .post("/api/ask")
        .acting_as(&user)
        .json(json!({ "question": "Octane?" }))
        .header("accept", "text/event-stream")
        .await;
    response.assert_ok();
    assert!(response.text().contains("event: done"));

    let rows = rows(&user).await?;
    assert_eq!(rows.len(), 1, "{rows:?}");
    assert_eq!((rows[0].0.as_str(), rows[0].2, rows[0].3), ("ask", 900, 40));
    Ok(())
}

#[laravel::test(app = budgeted)]
async fn an_analysis_records_the_summary_and_the_tag_run_separately(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let (bookmark, _http) = analysis_bookmark(&user).await?;
    let _summarizer = BookmarkSummarizer::fake().script([Reply::text("요약.").with_usage(usage(2_000, 90))]);
    let _suggester = TagSuggester::fake()
        .script([Reply::output(TagSuggestions { tags: vec!["php".to_owned()] }).with_usage(usage(2_100, 15))]);

    app.job(job(&bookmark)).await.assert_succeeded();

    let rows: Vec<_> = rows(&user).await?.into_iter().map(|(f, _, i, o)| (f, i, o)).collect();
    assert_eq!(rows, [("summary".to_owned(), 2_000, 90), ("tags".to_owned(), 2_100, 15)]);
    assert_eq!(ai_budget::used(user.id).await?, 4_205);
    Ok(())
}

// The limit

#[laravel::test(app = budgeted)]
async fn only_the_last_24_hours_count(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    spent(&user, 7_000, 25).await?;
    spent(&user, 3_000, 23).await?;
    spent(&User::factory().create().await?, 9_000, 1).await?;

    app.get("/api/ai/usage")
        .acting_as(&user)
        .header("accept", "application/json")
        .await
        .assert_ok()
        .assert_json(json!({ "used": 3_000, "limit": 10_000 }));
    Ok(())
}

#[laravel::test(app = budgeted)]
async fn the_usage_endpoint_needs_a_signed_in_user(app: Application) {
    app.get("/api/ai/usage").header("accept", "application/json").await.assert_unauthorized();
}

#[laravel::test(app = budgeted)]
async fn a_question_past_the_limit_is_refused_before_the_model_is_called(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let fake = BookmarkAssistant::fake().reply("답");
    spent(&user, 10_000, 1).await?;

    app.post("/api/ask")
        .acting_as(&user)
        .json(json!({ "question": "Octane?" }))
        .await
        .assert_status(429)
        .assert_json_path("message", ai_budget::MESSAGE);
    app.post("/api/ask")
        .acting_as(&user)
        .json(json!({ "question": "Octane?" }))
        .header("accept", "text/event-stream")
        .await
        .assert_status(429)
        .assert_json_path("message", ai_budget::MESSAGE);

    fake.assert_not_prompted();
    Ok(())
}

#[laravel::test(app = budgeted)]
async fn the_run_that_crosses_the_limit_still_finishes(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let _fake = BookmarkAssistant::fake().script([Reply::text("답이에요.").with_usage(usage(3_000, 100))]);
    spent(&user, 9_000, 1).await?;

    app.post("/api/ask").acting_as(&user).json(json!({ "question": "Octane?" })).await.assert_ok();

    assert_eq!(ai_budget::used(user.id).await?, 12_100);
    app.post("/api/ask").acting_as(&user).json(json!({ "question": "하나 더" })).await.assert_status(429);
    Ok(())
}

#[laravel::test(app = budgeted)]
async fn an_analysis_request_past_the_limit_is_refused_and_nothing_is_queued(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let bookmark = Bookmark::factory()
        .for_(Bookmark::user, &user)
        .create()
        .summary(Some("예전 요약".to_owned()))
        .ai_status("ready")
        .await?;
    let queue = queue::fake();
    spent(&user, 10_000, 1).await?;

    app.post(&format!("/api/bookmarks/{}/analysis", bookmark.id))
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_status(429)
        .assert_json_path("message", ai_budget::MESSAGE);

    queue.assert_nothing_pushed();
    let fresh = Bookmark::query().find_or_fail(bookmark.id).await?;
    assert_eq!((fresh.ai_status.as_str(), fresh.summary.as_deref()), ("ready", Some("예전 요약")));
    Ok(())
}

#[laravel::test(app = budgeted)]
async fn a_new_bookmark_past_the_limit_is_saved_without_an_analysis(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let queue = queue::fake();
    let _http = client::fake();
    spent(&user, 10_000, 1).await?;

    app.post("/api/bookmarks")
        .acting_as(&user)
        .json(json!({ "url": "https://example.com/new", "title": "새 글" }))
        .await
        .assert_status(201)
        .assert_json(json!({ "aiStatus": "none" }));

    queue.assert_pushed_times::<AnalyzeBookmark>(0);
    Ok(())
}

#[laravel::test(app = budgeted)]
async fn a_queued_analysis_does_not_call_the_models_once_the_budget_is_used_up(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let (bookmark, _http) = analysis_bookmark(&user).await?;
    let summarizer = BookmarkSummarizer::fake();
    let suggester = TagSuggester::fake();
    spent(&user, 10_000, 1).await?;

    app.job(job(&bookmark)).await.assert_succeeded();

    assert_eq!(Bookmark::query().find_or_fail(bookmark.id).await?.ai_status, "failed");
    summarizer.assert_not_prompted();
    suggester.assert_not_prompted();
    Ok(())
}
