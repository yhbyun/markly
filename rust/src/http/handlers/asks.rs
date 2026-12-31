use laravel::ai::{Agent, Participant};
use laravel::http::header::{ACCEPT, HeaderMap};
use laravel::http::sse::{Event, EventStream, Sender};
use laravel::http::{IntoResponse, Response};
use laravel::prelude::*;
use serde::Serialize;
use serde_json::json;

use crate::ai::BookmarkAssistant;
use crate::jobs::AnswerQuestion;
use crate::models::User;
use crate::support::{ai_budget, answers};

#[laravel::input]
#[validate(authenticated)]
pub struct Question {
    #[validate(required, max_length(500))]
    question: String,
    /// Left out for the first question; the id from the last answer to continue that conversation.
    #[validate(uuid)]
    conversation_id: Option<String>,
}

#[derive(Serialize)]
pub struct Answer {
    answer: String,
    sources: Vec<answers::Source>,
    conversation_id: Option<String>,
}

const MISSING: &str = "대화를 찾을 수 없습니다. 새 대화로 다시 물어봐주세요";

/// Answers a question from the signed-in user's own bookmarks. The agent carries the user's id,
/// and its tools read it from there. Without a conversation id the question starts a conversation
/// owned by the user; with one it continues it, and `for_user` checks that the user owns it.
/// A request that accepts text/event-stream gets the answer as it is written; see [`stream`].
pub async fn store(
    Authenticated(user): Authenticated<User>,
    headers: HeaderMap,
    Valid(form): Valid<Question>,
) -> laravel::Result<Response> {
    if ai_budget::exceeded(user.id).await? {
        laravel::abort!(429, ai_budget::MESSAGE);
    }
    let wants_stream = headers.get(ACCEPT).and_then(|v| v.to_str().ok()).is_some_and(|v| v.contains("text/event-stream"));
    if wants_stream {
        // Once the stream starts the status is 200, so the owner is checked before it.
        if let Some(id) = &form.conversation_id
            && !owns_conversation(&user, id).await?
        {
            laravel::abort!(404, MISSING);
        }
        return Ok(stream(user, form).into_response());
    }

    let result = (BookmarkAssistant { user_id: user.id })
        .for_user(&user)
        .conversation(form.conversation_id)
        .prompt(form.question)
        .await;
    let (answer, conversation_id) = match result {
        Ok(response) => {
            ai_budget::record(user.id, "ask", &response.usage, &response.model).await?;
            (response.output.trim().to_owned(), response.conversation_id)
        }
        Err(error) if error.status() == 404 => {
            laravel::abort!(404, MISSING);
        }
        Err(error) => {
            tracing::error!(%error, "ask failed");
            laravel::abort!(502, answers::FAILED);
        }
    };
    if answer.is_empty() {
        // The model can end on a tool call or an empty turn; there is nothing to show.
        laravel::abort!(502, answers::EMPTY);
    }

    let sources = answers::sources(user.id, &answer).await?;
    Ok(Json(Answer { answer, sources, conversation_id }).into_response())
}

#[laravel::input]
#[validate(authenticated)]
pub struct QueuedQuestion {
    #[validate(required, max_length(500))]
    question: String,
    #[validate(uuid)]
    conversation_id: Option<String>,
    /// Picked by the page, which listens for it on the user's channel before it posts.
    #[validate(required, uuid)]
    ask_id: String,
}

/// Queues the question for a worker and answers 202 right away. The worker sends the answer to
/// the user's private channel as "AskUpdate" messages tagged with `ask_id`; see [`AnswerQuestion`].
/// The budget and the conversation's owner are checked here, while the page can still get a status.
pub async fn queue(Authenticated(user): Authenticated<User>, Valid(form): Valid<QueuedQuestion>) -> laravel::Result<Response> {
    if ai_budget::exceeded(user.id).await? {
        laravel::abort!(429, ai_budget::MESSAGE);
    }
    if let Some(id) = &form.conversation_id
        && !owns_conversation(&user, id).await?
    {
        laravel::abort!(404, MISSING);
    }

    let ask_id = form.ask_id.clone();
    AnswerQuestion { user_id: user.id, question: form.question, conversation_id: form.conversation_id, ask_id: form.ask_id }
        .dispatch()
        .await?;

    Ok((StatusCode::ACCEPTED, Json(json!({ "ask_id": ask_id }))).into_response())
}

#[derive(laravel::db::FromRow)]
struct ConversationId {
    #[expect(dead_code, reason = "only whether a row exists matters")]
    id: String,
}

/// Whether the conversation was stored for this user, the same check `for_user` makes.
async fn owns_conversation(user: &User, id: &str) -> laravel::Result<bool> {
    let (participant_type, participant_id) = user.participant_identity();
    let row: Option<ConversationId> = laravel::db::table("agent_conversations")
        .select(["id"])
        .filter(laravel::db::col("id").eq(id))
        .filter(laravel::db::col("participant_type").eq(participant_type.as_str()))
        .filter(laravel::db::col("participant_id").eq(participant_id.as_str()))
        .first()
        .await?;
    Ok(row.is_some())
}

/// Server-sent events with the steps [`answers::stream`] produces.
fn stream(user: User, form: Question) -> EventStream {
    EventStream::channel(async move |sse| {
        answers::stream(&user, form.question, form.conversation_id, &mut Sse(sse)).await
    })
    .without_end_event()
}

struct Sse(Sender);

impl answers::Steps for Sse {
    async fn step(&mut self, kind: &'static str, data: serde_json::Value) -> laravel::Result<()> {
        self.0.send(Event::new(kind, Json(data))).await
    }
}

/// The tokens the signed-in user spent in the last 24 hours, and the limit.
pub async fn usage(Authenticated(user): Authenticated<User>) -> laravel::Result<Json<ai_budget::Summary>> {
    Ok(Json(ai_budget::of(user.id).await?))
}
