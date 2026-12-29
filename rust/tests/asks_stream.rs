use app::ai::BookmarkAssistant;
use app::models::{Bookmark, User};
use laravel::ai::{Agent, Reply};
use laravel::testing::prelude::*;

/// Posts a question asking for server-sent events and returns them as (name, data) pairs.
async fn ask_stream(app: &Application, user: &User, body: serde_json::Value) -> Vec<(String, serde_json::Value)> {
    let response = app
        .post("/api/ask")
        .acting_as(user)
        .json(body)
        .header("accept", "text/event-stream")
        .await;
    response.assert_ok();
    assert!(response.header("content-type").unwrap_or_default().contains("text/event-stream"));

    let text = response.text();
    let events: Vec<_> = text
        .split("\n\n")
        .filter_map(|block| {
            let name = block.lines().find_map(|l| l.strip_prefix("event:"))?.trim().to_owned();
            let data = block.lines().find_map(|l| l.strip_prefix("data:"))?.trim();
            Some((name, serde_json::from_str(data).expect("event data is JSON")))
        })
        .collect();
    assert!(!events.is_empty(), "no events in {text:?}");
    events
}

#[laravel::test]
async fn the_answer_streams_as_deltas_and_ends_with_the_whole_answer(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let octane = Bookmark::factory().for_(Bookmark::user, &user).create().title("Octane").url("https://laravel.com/docs/octane").await?;
    let answer = format!("Octane은 [#{}]에 있어요.", octane.id);
    let _fake = BookmarkAssistant::fake().reply(answer.clone());

    let events = ask_stream(&app, &user, json!({ "question": "Octane 글?" })).await;

    let text: String = events.iter().filter(|(n, _)| n == "delta").map(|(_, d)| d["text"].as_str().unwrap()).collect();
    assert_eq!(text, answer);
    let (name, done) = events.last().unwrap();
    assert_eq!(name, "done");
    assert_eq!(done["answer"], answer);
    assert_eq!(done["sources"], json!([{ "id": octane.id, "title": "Octane", "url": "https://laravel.com/docs/octane" }]));
    assert!(done["conversation_id"].is_string());

    Ok(())
}

#[laravel::test]
async fn a_search_shows_up_as_a_tool_event_before_the_answer(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let _fake = BookmarkAssistant::fake()
        .script([Reply::call("search_bookmarks", json!({ "query": "octane" })), Reply::text("없어요.")])
        .prevent_stray_prompts();

    let events = ask_stream(&app, &user, json!({ "question": "Octane 글?" })).await;

    assert_eq!(events[0], ("tool".to_owned(), json!({ "name": "search_bookmarks" })));
    let (name, done) = events.last().unwrap();
    assert_eq!((name.as_str(), &done["answer"]), ("done", &json!("없어요.")));

    Ok(())
}

#[laravel::test]
async fn a_streamed_answer_continues_the_conversation(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let _fake = BookmarkAssistant::fake().reply_with(|_| "네.".into());

    let first = ask_stream(&app, &user, json!({ "question": "하나" })).await;
    let id = first.last().unwrap().1["conversation_id"].clone();
    let second = ask_stream(&app, &user, json!({ "question": "둘", "conversation_id": id })).await;

    assert_eq!(second.last().unwrap().1["conversation_id"], id);
    Ok(())
}

#[laravel::test]
async fn a_model_failure_or_an_empty_answer_ends_with_an_error_event(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    {
        let _fake = BookmarkAssistant::fake().prevent_stray_prompts();
        let events = ask_stream(&app, &user, json!({ "question": "hi" })).await;
        assert_eq!(events.last().unwrap(), &("error".to_owned(), json!({ "message": "AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요" })));
    }
    let _fake = BookmarkAssistant::fake().reply("   ");
    let events = ask_stream(&app, &user, json!({ "question": "hi" })).await;
    assert_eq!(events.last().unwrap(), &("error".to_owned(), json!({ "message": "AI가 답을 마무리하지 못했습니다. 질문을 바꿔 다시 시도해주세요" })));

    Ok(())
}

#[laravel::test]
async fn bad_input_and_another_users_conversation_are_refused_before_the_stream(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let other = User::factory().create().await?;
    let fake = BookmarkAssistant::fake().reply_with(|_| "네.".into());
    let theirs = ask_stream(&app, &other, json!({ "question": "비밀" })).await.last().unwrap().1["conversation_id"].clone();

    let sse = |body: serde_json::Value| app.post("/api/ask").acting_as(&user).json(body).header("accept", "text/event-stream");
    sse(json!({})).await.assert_status(422);
    sse(json!({ "question": "hi", "conversation_id": theirs })).await.assert_status(404);
    sse(json!({ "question": "hi", "conversation_id": "0195f2a0-0000-7000-8000-000000000000" })).await.assert_status(404);

    fake.assert_prompted_times(1);
    Ok(())
}
