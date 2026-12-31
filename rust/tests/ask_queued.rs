use std::time::Duration;

use app::ai::BookmarkAssistant;
use app::jobs::AnswerQuestion;
use app::models::{AiUsage, Bookmark, User};
use app::support::ai_budget;
use laravel::ai::{Agent, Reply};
use laravel::broadcast::{self, BroadcastFake};
use laravel::model::create;
use laravel::queue;
use laravel::testing::prelude::*;
use serde_json::Value;

const ASK_ID: &str = "0195f2a0-1111-7000-8000-000000000001";

fn job(user: &User, question: &str, conversation_id: Option<String>) -> AnswerQuestion {
    AnswerQuestion { user_id: user.id, question: question.to_owned(), conversation_id, ask_id: ASK_ID.to_owned() }
}

/// The "AskUpdate" payloads, in order. Each went straight to the owner's private channel.
fn updates(broadcasts: &BroadcastFake, user: &User) -> Vec<Value> {
    let sent = broadcasts.broadcast_named("AskUpdate");
    for update in &sent {
        assert_eq!(update.channels, [format!("private-users.{}", user.id)]);
        assert!(!update.queued, "an update waits for no delivery job");
    }
    sent.into_iter().map(|update| update.payload).collect()
}

#[laravel::test]
async fn a_queued_question_answers_202_and_goes_on_the_asks_queue(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let queue = queue::fake();
    let fake = BookmarkAssistant::fake().reply("답");

    app.post("/api/ask/queued")
        .acting_as(&user)
        .json(json!({ "question": "Octane 글?", "ask_id": ASK_ID }))
        .await
        .assert_status(202)
        .assert_json(json!({ "ask_id": ASK_ID }));

    queue.assert_pushed_where::<AnswerQuestion>(|pushed| {
        let job = pushed.job();
        pushed.queue() == "asks" && job.user_id == user.id && job.question == "Octane 글?" && job.ask_id == ASK_ID && job.conversation_id.is_none()
    });
    fake.assert_not_prompted();
    Ok(())
}

#[laravel::test]
async fn a_guest_and_bad_input_are_refused(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let queue = queue::fake();

    app.post("/api/ask/queued")
        .header("accept", "application/json")
        .json(json!({ "question": "hi", "ask_id": ASK_ID }))
        .await
        .assert_unauthorized();
    let post = |body: Value| app.post("/api/ask/queued").acting_as(&user).json(body);
    post(json!({ "question": "hi" })).await.assert_status(422);
    post(json!({ "question": "hi", "ask_id": "1" })).await.assert_status(422);
    post(json!({ "ask_id": ASK_ID })).await.assert_status(422);

    queue.assert_pushed_times::<AnswerQuestion>(0);
    Ok(())
}

#[laravel::test]
async fn another_users_conversation_is_refused_before_it_is_queued(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let other = User::factory().create().await?;
    let _fake = BookmarkAssistant::fake().reply_with(|_| "네.".into());
    let theirs = app.post("/api/ask").acting_as(&other).json(json!({ "question": "비밀" })).await.json()["conversation_id"].clone();
    let queue = queue::fake();

    app.post("/api/ask/queued")
        .acting_as(&user)
        .json(json!({ "question": "hi", "conversation_id": theirs, "ask_id": ASK_ID }))
        .await
        .assert_status(404);

    queue.assert_pushed_times::<AnswerQuestion>(0);
    Ok(())
}

fn budgeted() -> Application {
    app::testing::configure().with_env("AI_TOKENS_PER_DAY", "10000").create()
}

#[laravel::test(app = budgeted)]
async fn a_spent_budget_is_refused_before_it_is_queued(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    create!(AiUsage {
        user_id: user.id,
        feature: "ask".to_owned(),
        model: None::<String>,
        input_tokens: 10_000,
        output_tokens: 0,
        created_at: laravel::now() - Duration::from_secs(60 * 60),
    })
    .await?;
    let queue = queue::fake();

    app.post("/api/ask/queued")
        .acting_as(&user)
        .json(json!({ "question": "hi", "ask_id": ASK_ID }))
        .await
        .assert_status(429)
        .assert_json_path("message", ai_budget::MESSAGE);

    queue.assert_pushed_times::<AnswerQuestion>(0);
    Ok(())
}

#[laravel::test]
async fn the_job_sends_each_step_to_the_owners_channel(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let octane = Bookmark::factory().for_(Bookmark::user, &user).create().title("Octane").url("https://laravel.com/docs/octane").await?;
    let answer = format!("Octane은 [#{}]에 있어요.", octane.id);
    let _fake = BookmarkAssistant::fake()
        .script([Reply::call("search_bookmarks", json!({ "query": "octane" })), Reply::text(answer.clone())])
        .prevent_stray_prompts();
    let broadcasts = broadcast::fake();

    app.job(job(&user, "Octane 글?", None)).await.assert_succeeded();

    let updates = updates(&broadcasts, &user);
    assert_eq!(updates[0], json!({ "ask_id": ASK_ID, "type": "tool", "name": "search_bookmarks" }));
    let text: String = updates.iter().filter(|u| u["type"] == "delta").map(|u| u["text"].as_str().unwrap()).collect();
    assert_eq!(text, answer);
    let done = updates.last().unwrap();
    assert_eq!(done["ask_id"], ASK_ID);
    assert_eq!(done["type"], "done");
    assert_eq!(done["sources"], json!([{ "id": octane.id, "title": "Octane", "url": "https://laravel.com/docs/octane" }]));
    assert!(done["conversation_id"].is_string());
    // The page has the text from the deltas; a long answer would push the message past Reverb's limit.
    assert!(done.get("answer").is_none());
    Ok(())
}

#[laravel::test]
async fn a_queued_answer_continues_the_conversation(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let _fake = BookmarkAssistant::fake().reply_with(|_| "네.".into());
    let broadcasts = broadcast::fake();

    app.job(job(&user, "하나", None)).await.assert_succeeded();
    let id = updates(&broadcasts, &user).last().unwrap()["conversation_id"].as_str().unwrap().to_owned();
    app.job(job(&user, "둘", Some(id.clone()))).await.assert_succeeded();

    assert_eq!(updates(&broadcasts, &user).last().unwrap()["conversation_id"], id);
    Ok(())
}

#[laravel::test]
async fn a_model_failure_or_an_empty_answer_sends_an_error_update(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let error = |message: &str| json!({ "ask_id": ASK_ID, "type": "error", "message": message });
    {
        let _fake = BookmarkAssistant::fake().prevent_stray_prompts();
        let broadcasts = broadcast::fake();
        app.job(job(&user, "hi", None)).await.assert_succeeded();
        assert_eq!(updates(&broadcasts, &user), [error("AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요")]);
    }
    let _fake = BookmarkAssistant::fake().reply("   ");
    let broadcasts = broadcast::fake();
    app.job(job(&user, "hi", None)).await.assert_succeeded();
    assert_eq!(updates(&broadcasts, &user).last().unwrap(), &error("AI가 답을 마무리하지 못했습니다. 질문을 바꿔 다시 시도해주세요"));
    Ok(())
}
