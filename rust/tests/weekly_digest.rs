use std::time::Duration;

use app::models::{Bookmark, User};
use app::notifications::{WeeklyDigest, unsubscribe_url};
use laravel::model::update;
use laravel::notification;
use laravel::testing::prelude::*;

async fn saved_days_ago(user: &User, days: u64) -> laravel::Result<Bookmark> {
    let at = laravel::now() - Duration::from_secs(days * 24 * 60 * 60);
    Bookmark::factory().for_(Bookmark::user, user).create().created_at(at).await
}

async fn opted_out() -> laravel::Result<User> {
    User::factory().create().weekly_digest(false).await
}

#[laravel::test]
async fn the_command_queues_a_digest_only_for_users_who_saved_something_this_week_and_want_one(app: Application) -> laravel::Result<()> {
    let notifications = notification::fake();
    let active = User::factory().create().await?;
    let idle = User::factory().create().await?;
    let off = opted_out().await?;
    saved_days_ago(&active, 2).await?;
    saved_days_ago(&idle, 10).await?;
    saved_days_ago(&off, 1).await?;

    app.command("markly:send-digests").await.assert_successful().assert_error_output_contains("Queued 1 digest(s).");

    notifications.assert_sent_to_where::<WeeklyDigest>(&active, |sent| sent.queued() && sent.mail().is_some());
    notifications.assert_not_sent_to::<WeeklyDigest>(&idle);
    notifications.assert_not_sent_to::<WeeklyDigest>(&off);
    notifications.assert_sent_times::<WeeklyDigest>(1);
    Ok(())
}

#[laravel::test]
async fn the_mail_lists_this_weeks_bookmarks_newest_first_with_their_summaries(app: Application) -> laravel::Result<()> {
    let notifications = notification::fake();
    let user = User::factory().create().await?;
    let old = saved_days_ago(&user, 9).await?;
    let mut queues = saved_days_ago(&user, 3).await?;
    update!(queues { title: "Queues", url: "https://laravel.com/docs/queues", summary: Some("큐 문서") }).await?;
    let mut octane = saved_days_ago(&user, 1).await?;
    update!(octane { title: "Octane", url: "https://laravel.com/docs/octane" }).await?;

    app.command("markly:send-digests").await.assert_successful();

    let sent = notifications.sent::<WeeklyDigest>();
    let mail = sent[0].mail().expect("a mail");
    assert_eq!(mail.subject(), "이번 주에 저장한 북마크 2개");
    let html = mail.html().expect("an HTML body").to_owned();
    let (at_octane, at_queues) = (html.find("https://laravel.com/docs/octane"), html.find("https://laravel.com/docs/queues"));
    assert!(at_octane.is_some() && at_octane < at_queues, "Octane should come first:\n{html}");
    for want in ["큐 문서", "Markly 열기", "수신 거부"] {
        assert!(html.contains(want), "mail is missing {want:?}");
    }
    assert!(!html.contains(&old.title), "mail lists a bookmark from before the week");
    assert!(html.contains(&unsubscribe_url(&user)?), "mail is missing the signed unsubscribe link");
    let text = mail.text().expect("a text body");
    assert!(text.contains("지난 한 주의 북마크예요") && text.contains("이 링크를 여세요"), "text body: {text}");
    Ok(())
}

#[laravel::test]
async fn the_mail_shows_ten_bookmarks_and_counts_the_rest(app: Application) -> laravel::Result<()> {
    let notifications = notification::fake();
    let user = User::factory().create().await?;
    for _ in 0..12 {
        saved_days_ago(&user, 1).await?;
    }

    app.command("markly:send-digests").await.assert_successful();

    let sent = notifications.sent::<WeeklyDigest>();
    let digest = sent[0].notification();
    assert_eq!((digest.bookmarks.len(), digest.total), (10, 12));
    let mail = sent[0].mail().expect("a mail");
    assert_eq!(mail.subject(), "이번 주에 저장한 북마크 12개");
    assert!(mail.html().unwrap_or_default().contains("외 2개는 Markly에서 볼 수 있어요."));
    Ok(())
}

#[laravel::test]
async fn the_digest_runs_on_monday_at_midnight_utc(app: Application) {
    app.command("schedule:list").await.assert_successful().assert_output_contains("0 0 * * 1");
}

#[laravel::test]
async fn the_user_menu_switch_turns_the_digest_off_and_on(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let patch = |body: serde_json::Value| app.patch("/api/digest").acting_as(&user).json(body);

    patch(json!({ "enabled": false })).await.assert_ok().assert_json(json!({ "weeklyDigest": false }));
    assert!(!User::find_or_fail(user.id).await?.weekly_digest);

    patch(json!({ "enabled": true })).await.assert_ok().assert_json(json!({ "weeklyDigest": true }));
    patch(json!({})).await.assert_status(422);
    patch(json!({ "enabled": "sometimes" })).await.assert_status(422);
    Ok(())
}

#[laravel::test]
async fn the_switch_needs_a_signed_in_user(app: Application) {
    app.patch("/api/digest").header("accept", "application/json").json(json!({ "enabled": false })).await.assert_unauthorized();
}

#[laravel::test]
async fn the_signed_link_asks_first_and_the_button_unsubscribes_signed_out(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let link = unsubscribe_url(&user)?;

    app.get(&link).await.assert_ok().assert_inertia().component("Unsubscribe").equals("email", user.email.as_str()).equals("unsubscribed", false);
    assert!(User::find_or_fail(user.id).await?.weekly_digest);

    app.post(&link).json(json!({})).await.assert_status(204);
    assert!(!User::find_or_fail(user.id).await?.weekly_digest);
    app.get(&link).await.assert_inertia().component("Unsubscribe").equals("unsubscribed", true);
    Ok(())
}

#[laravel::test]
async fn a_link_without_a_valid_signature_or_for_another_user_is_refused(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let other = User::factory().create().await?;
    let link = unsubscribe_url(&user)?;
    let (unsigned, _) = link.split_once('?').unwrap();

    app.get(unsigned).await.assert_forbidden();
    let for_other = link.replace(&format!("/{}?", user.id), &format!("/{}?", other.id));
    app.post(&for_other).json(json!({})).await.assert_forbidden();
    app.post(format!("{link}x")).json(json!({})).await.assert_forbidden();

    assert!(User::find_or_fail(user.id).await?.weekly_digest);
    assert!(User::find_or_fail(other.id).await?.weekly_digest);
    Ok(())
}

#[laravel::test]
async fn a_new_user_gets_the_digest(_app: Application) -> laravel::Result<()> {
    assert!(User::factory().create().await?.weekly_digest);
    Ok(())
}

#[laravel::test]
async fn the_shared_user_props_carry_the_digest_setting(app: Application) -> laravel::Result<()> {
    let user = opted_out().await?;

    app.get("/").acting_as(&user).await.assert_inertia().component("Dashboard").equals("auth.user.weeklyDigest", false);
    Ok(())
}
