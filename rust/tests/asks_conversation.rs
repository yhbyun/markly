use app::ai::{ASK_HISTORY, BookmarkAssistant};
use app::models::{Bookmark, User};
use laravel::ai::{Agent, Message, Reply, Role};
use laravel::testing::prelude::*;
use laravel::time::ToSpan;

/// Posts a question and returns the conversation id from the answer.
async fn ask(app: &Application, user: &User, question: &str, conversation_id: Option<&str>) -> String {
    let response = app
        .post("/api/ask")
        .acting_as(user)
        .json(json!({ "question": question, "conversation_id": conversation_id }))
        .await
        .assert_ok()
        .json();
    response["conversation_id"].as_str().expect("an answer carries a conversation id").to_owned()
}

/// What the model got with a prompt, as "role: text" lines, tool messages included.
fn sent(messages: &[Message]) -> Vec<String> {
    messages
        .iter()
        .map(|m| {
            let role = match m.role {
                Role::System => "system",
                Role::User => "user",
                Role::Assistant => "assistant",
                Role::Tool => "tool",
            };
            let mut text = m.text();
            for call in m.tool_calls() {
                text += &format!("call {}", call.name);
            }
            for result in m.tool_results_iter() {
                text += &format!("result {}", result.name);
            }
            format!("{role}: {text}")
        })
        .collect()
}

#[derive(Debug, laravel::db::FromRow)]
struct ConversationRow {
    participant_id: String,
    title: String,
}

#[laravel::test]
async fn a_first_question_starts_a_conversation_the_user_owns(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let _fake = BookmarkAssistant::fake().reply("아직 없어요.");

    let id = ask(&app, &user, "Octane 글 있어?", None).await;

    let row: ConversationRow = laravel::db::table("agent_conversations")
        .filter(laravel::db::col("id").eq(id.as_str()))
        .first()
        .await?
        .expect("the conversation is stored");
    assert_eq!(row.participant_id, user.id.to_string());
    assert_eq!(row.title, "Octane 글 있어?");

    Ok(())
}

#[laravel::test]
async fn a_follow_up_question_is_sent_with_the_earlier_turns_and_their_tool_results(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    Bookmark::factory().for_(Bookmark::user, &user).create().title("Queues").await?;
    let fake = BookmarkAssistant::fake()
        .script([Reply::call("search_bookmarks", json!({ "query": "queue" })), Reply::text("Queues [#1]가 있어요.")])
        .reply("그 글은 재시도를 다뤄요.")
        .prevent_stray_prompts();

    let id = ask(&app, &user, "큐 글?", None).await;
    assert_eq!(ask(&app, &user, "그 글은 무슨 내용?", Some(&id)).await, id);

    let follow_up = fake.recorded().pop().expect("two prompts");
    assert_eq!(
        sent(&follow_up.messages),
        vec![
            "user: 큐 글?",
            "assistant: call search_bookmarks",
            "tool: result search_bookmarks",
            "assistant: Queues [#1]가 있어요.",
            "user: 그 글은 무슨 내용?",
        ],
    );

    Ok(())
}

#[laravel::test]
async fn without_a_conversation_id_every_question_starts_over(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let _fake = BookmarkAssistant::fake().reply_with(|_| "네.".into());

    assert_ne!(ask(&app, &user, "a", None).await, ask(&app, &user, "b", None).await);

    Ok(())
}

#[laravel::test]
async fn another_users_conversation_cannot_be_continued(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let other = User::factory().create().await?;
    let fake = BookmarkAssistant::fake().reply_with(|_| "비밀은 [#7].".into());
    let theirs = ask(&app, &other, "비밀 글?", None).await;

    app.post("/api/ask")
        .acting_as(&user)
        .json(json!({ "question": "방금 뭐라고 했지?", "conversation_id": theirs }))
        .await
        .assert_status(404)
        .assert_json_path("message", "대화를 찾을 수 없습니다. 새 대화로 다시 물어봐주세요");

    fake.assert_prompted_times(1);
    Ok(())
}

#[laravel::test]
async fn an_unknown_or_malformed_conversation_id_is_refused(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let fake = BookmarkAssistant::fake().prevent_stray_prompts();

    app.post("/api/ask")
        .acting_as(&user)
        .json(json!({ "question": "hi", "conversation_id": "0195f2a0-0000-7000-8000-000000000000" }))
        .await
        .assert_status(404);
    app.post("/api/ask").acting_as(&user).json(json!({ "question": "hi", "conversation_id": "nope" })).await.assert_status(422);

    fake.assert_not_prompted();
    Ok(())
}

#[laravel::test]
async fn only_the_latest_messages_are_sent_back_to_the_model(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let fake = BookmarkAssistant::fake().reply_with(|_| "네.".into());

    let mut id: Option<String> = None;
    for i in 1..=12 {
        if i == 11 {
            app.travel(1.minute()); // past the ten-a-minute limit
        }
        id = Some(ask(&app, &user, &format!("q{i}"), id.as_deref()).await);
    }

    // Eleven earlier turns are 22 stored messages; the twelfth question goes out with the latest 20.
    let last = sent(&fake.recorded().pop().expect("twelve prompts").messages);
    assert_eq!(last.len(), ASK_HISTORY + 1);
    assert_eq!(last[0], "user: q2");

    Ok(())
}
