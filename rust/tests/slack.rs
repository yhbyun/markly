use app::models::{Bookmark, User};
use app::notifications::{DIGEST_SHOWN, WeeklyDigest};
use laravel::http::client;
use laravel::model::update;
use laravel::notification;
use laravel::testing::prelude::*;
use serde_json::{Value, json};

const WEBHOOK: &str = "https://hooks.slack.com/services/T000/B000/secret";

/// A user with a saved webhook, encrypted by the update like the dialog's.
async fn slack_user() -> laravel::Result<User> {
    let mut user = User::factory().create().await?;
    update!(user { slack_webhook_url: WEBHOOK }).await?;
    User::find_or_fail(user.id).await
}

async fn bookmark(user: &User, title: &str, url: &str, summary: Option<&str>) -> laravel::Result<Bookmark> {
    Bookmark::factory().for_(Bookmark::user, user).create().title(title).url(url).summary(summary).await
}

#[laravel::test]
async fn a_user_saves_a_webhook_which_is_stored_encrypted_and_never_sent_back(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.put("/api/slack").acting_as(&user).json(json!({ "webhook_url": WEBHOOK })).await
        .assert_ok()
        .assert_json(json!({ "slackConnected": true }));

    app.assert_database_missing("users", json!({ "slack_webhook_url": WEBHOOK })).await;
    let fresh = User::find_or_fail(user.id).await?;
    assert_eq!(fresh.slack_webhook_url.as_deref().map(String::as_str), Some(WEBHOOK));
    // acting_as uses the model it's given, so the reloaded one, which has the webhook.
    app.get("/").acting_as(&fresh).await
        .assert_inertia()
        .component("Dashboard")
        .equals("auth.user.slackConnected", true);
    app.get("/").acting_as(&fresh).await.assert_dont_see("hooks.slack.com");
    Ok(())
}

#[laravel::test]
async fn only_slack_webhook_urls_are_accepted(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    for url in [
        "https://example.com/services/T000/B000/x",
        "http://127.0.0.1:8000/api/bookmarks",
        "http://hooks.slack.com/services/T000/B000/x",
        "https://hooks.slack.com.evil.test/services/x",
        "hooks.slack.com/services/x",
    ] {
        app.put("/api/slack").acting_as(&user).json(json!({ "webhook_url": url })).await
            .assert_status(422)
            .assert_invalid(&["webhook_url"]);
    }
    Ok(())
}

#[laravel::test]
async fn disconnecting_forgets_the_webhook(app: Application) -> laravel::Result<()> {
    let user = slack_user().await?;

    app.delete("/api/slack").acting_as(&user).json(json!({})).await
        .assert_ok()
        .assert_json(json!({ "slackConnected": false }));

    assert!(User::find_or_fail(user.id).await?.slack_webhook_url.is_none());
    Ok(())
}

#[laravel::test]
async fn the_test_message_is_posted_to_the_users_webhook_right_away(app: Application) -> laravel::Result<()> {
    let http = client::fake();
    let user = slack_user().await?;

    app.post("/api/slack/test").acting_as(&user).json(json!({})).await.assert_no_content();

    http.assert_sent_count(1);
    http.assert_sent(|request| request.url() == WEBHOOK && request.data()["text"] == "Markly가 이 채널에 연결됐어요");
    Ok(())
}

#[laravel::test]
async fn a_webhook_slack_refuses_gives_a_422_with_a_message(app: Application) -> laravel::Result<()> {
    let _http = client::fake().with("hooks.slack.com/*", client::response().status(404).body("no_service"));
    let user = slack_user().await?;

    app.post("/api/slack/test").acting_as(&user).json(json!({})).await
        .assert_status(422)
        .assert_json_path("message", "Slack이 메시지를 받지 않았어요. webhook URL을 확인해주세요.");
    Ok(())
}

#[laravel::test]
async fn the_test_message_needs_a_saved_webhook(app: Application) -> laravel::Result<()> {
    let http = client::fake();
    let user = User::factory().create().await?;

    app.post("/api/slack/test").acting_as(&user).json(json!({})).await.assert_status(409);

    http.assert_nothing_sent();
    Ok(())
}

#[laravel::test]
async fn the_slack_routes_need_a_signed_in_user(app: Application) -> laravel::Result<()> {
    app.put("/api/slack").header("accept", "application/json").json(json!({ "webhook_url": WEBHOOK })).await.assert_unauthorized();
    app.post("/api/slack/test").header("accept", "application/json").json(json!({})).await.assert_unauthorized();
    Ok(())
}

#[laravel::test]
async fn the_digest_goes_to_slack_only_once_a_webhook_is_saved(_app: Application) -> laravel::Result<()> {
    let http = client::fake();
    let without = User::factory().create().await?;
    let with = slack_user().await?;
    let queues = bookmark(&with, "Queues", "https://laravel.com/docs/queues", None).await?;
    let digest = || WeeklyDigest { bookmarks: vec![queues.clone()], total: 1 };

    notification::to(&without).send(digest()).await?;
    notification::to(&with).send(digest()).await?;

    http.assert_sent_count(1);
    http.assert_sent(|request| request.url() == WEBHOOK);
    Ok(())
}

#[laravel::test]
async fn the_slack_digest_links_the_bookmarks_and_escapes_what_users_wrote(_app: Application) -> laravel::Result<()> {
    let http = client::fake();
    let user = slack_user().await?;
    let bookmarks = vec![bookmark(&user, "Tips <!channel> & tricks", "https://example.com/a?b=1&c=2|x", Some("a > b")).await?];

    notification::to(&user).send(WeeklyDigest { bookmarks, total: 1 }).await?;

    let body = http.sent()[0].data();
    assert_eq!(body["blocks"][0]["text"]["text"], "이번 주에 저장한 북마크 1개");
    assert_eq!(
        body["blocks"][1]["text"]["text"],
        "*<https://example.com/a?b=1&c=2%7Cx|Tips &lt;!channel&gt; &amp; tricks>*\na &gt; b"
    );
    assert_eq!(body["blocks"][2]["elements"][0]["text"]["text"], "Markly 열기");
    Ok(())
}

#[laravel::test]
async fn the_slack_digest_shows_ten_bookmarks_and_counts_the_rest(_app: Application) -> laravel::Result<()> {
    let http = client::fake();
    let user = slack_user().await?;
    let mut bookmarks = Vec::new();
    for _ in 0..DIGEST_SHOWN {
        bookmarks.push(bookmark(&user, "Post", "https://example.com", None).await?);
    }

    notification::to(&user).send(WeeklyDigest { bookmarks, total: 12 }).await?;

    let body = http.sent()[0].data();
    let blocks = body["blocks"].as_array().expect("blocks");
    let sections = blocks.iter().filter(|b| b["type"] == "section").count();
    let context: Option<&Value> = blocks.iter().find(|b| b["type"] == "context");
    assert_eq!(sections, 10);
    assert_eq!(context.map(|c| c["elements"][0]["text"].clone()), Some(json!("외 2개는 Markly에서 볼 수 있어요.")));
    Ok(())
}
