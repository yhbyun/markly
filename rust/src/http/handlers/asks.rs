use laravel::ai::{Agent, Event as AiEvent, Participant};
use laravel::http::header::{ACCEPT, HeaderMap};
use laravel::http::sse::{Event, EventStream};
use laravel::http::{IntoResponse, Response};
use laravel::prelude::*;
use laravel::stream::StreamExt;
use serde::Serialize;
use serde_json::json;

use crate::ai::BookmarkAssistant;
use crate::models::{Bookmark, User};
use crate::support::ai_budget;

#[laravel::input]
#[validate(authenticated)]
pub struct Question {
    #[validate(required, max_length(500))]
    question: String,
    /// Left out for the first question; the id from the last answer to continue that conversation.
    #[validate(uuid)]
    conversation_id: Option<String>,
}

/// A bookmark the answer cites.
#[derive(Debug, Serialize)]
pub struct Source {
    pub id: u64,
    pub title: String,
    pub url: String,
}

#[derive(Serialize)]
pub struct Answer {
    answer: String,
    sources: Vec<Source>,
    conversation_id: Option<String>,
}

const FAILED: &str = "AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요";
const EMPTY: &str = "AI가 답을 마무리하지 못했습니다. 질문을 바꿔 다시 시도해주세요";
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
            laravel::abort!(502, FAILED);
        }
    };
    if answer.is_empty() {
        // The model can end on a tool call or an empty turn; there is nothing to show.
        laravel::abort!(502, EMPTY);
    }

    let sources = sources(user.id, &answer).await?;
    Ok(Json(Answer { answer, sources, conversation_id }).into_response())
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

/// Server-sent events: "tool" when the assistant starts a search, "delta" for each piece of
/// text, then "done" with the whole answer, its sources and the conversation id, or "error".
/// Text written before a tool call is thrown away, like the page does on a "tool" event, so the
/// answer is what the model wrote after its last search.
fn stream(user: User, form: Question) -> EventStream {
    let user_id = user.id;
    let mut events = (BookmarkAssistant { user_id })
        .for_user(&user)
        .conversation(form.conversation_id)
        .prompt(form.question)
        .stream();

    EventStream::channel(async move |sse| {
        let mut answer = String::new();
        let mut conversation_id = None;
        while let Some(event) = events.next().await {
            match event {
                Ok(AiEvent::TextDelta { delta, .. }) => {
                    answer.push_str(&delta);
                    sse.send(Event::new("delta", Json(json!({ "text": delta })))).await?;
                }
                Ok(AiEvent::ToolCall(call)) => {
                    answer.clear();
                    sse.send(Event::new("tool", Json(json!({ "name": call.name })))).await?;
                }
                Ok(AiEvent::Finished(response)) => {
                    // The answer is already on the screen; a lost usage row is only logged.
                    if let Err(error) = ai_budget::record(user_id, "ask", &response.usage, &response.model).await {
                        tracing::error!(%error, "ask usage not saved");
                    }
                    conversation_id = response.conversation_id;
                }
                Ok(_) => {}
                Err(error) => {
                    tracing::error!(%error, "ask stream failed");
                    sse.send(Event::new("error", Json(json!({ "message": FAILED })))).await?;
                    return Ok(());
                }
            }
        }

        let answer = answer.trim().to_owned();
        if answer.is_empty() {
            sse.send(Event::new("error", Json(json!({ "message": EMPTY })))).await?;
            return Ok(());
        }
        let sources = sources(user_id, &answer).await?;
        sse.send(Event::new("done", Json(json!({ "answer": answer, "sources": sources, "conversation_id": conversation_id })))).await?;
        Ok(())
    })
    .without_end_event()
}

/// The bookmarks the answer cites as `[#id]`, in the order it cites them. Ids are looked up among
/// the user's own bookmarks again, so an id the model made up turns into nothing.
pub async fn sources(user_id: u64, answer: &str) -> laravel::Result<Vec<Source>> {
    let mut ids: Vec<u64> = Vec::new();
    for part in answer.split("[#").skip(1) {
        if let Some((digits, _)) = part.split_once(']')
            && let Ok(id) = digits.parse::<u64>()
            && !ids.contains(&id)
        {
            ids.push(id);
        }
    }
    if ids.is_empty() {
        return Ok(Vec::new());
    }

    let found = Bookmark::query()
        .filter(Bookmark::user_id.eq(user_id))
        .filter(Bookmark::id.is_in(ids.clone()))
        .get()
        .await?;

    Ok(ids
        .into_iter()
        .filter_map(|id| found.iter().find(|b| b.id == id))
        .map(|b| Source { id: b.id, title: b.title.clone(), url: b.url.clone() })
        .collect())
}

/// The tokens the signed-in user spent in the last 24 hours, and the limit.
pub async fn usage(Authenticated(user): Authenticated<User>) -> laravel::Result<Json<ai_budget::Summary>> {
    Ok(Json(ai_budget::of(user.id).await?))
}
