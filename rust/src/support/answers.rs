//! The steps of answering a question, shared by the server-sent events response and the queued
//! job that sends the same steps over Reverb.

use laravel::ai::{Agent, Event as AiEvent};
use laravel::stream::StreamExt;
use serde::Serialize;
use serde_json::{Value, json};

use crate::ai::BookmarkAssistant;
use crate::models::{Bookmark, User};
use crate::support::ai_budget;

pub const FAILED: &str = "AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요";
pub const EMPTY: &str = "AI가 답을 마무리하지 못했습니다. 질문을 바꿔 다시 시도해주세요";

/// A bookmark the answer cites.
#[derive(Debug, Serialize)]
pub struct Source {
    pub id: u64,
    pub title: String,
    pub url: String,
}

/// Where the steps of an answer go: an event stream or a broadcast channel. The future is `Send`
/// so a queued job can await it.
pub trait Steps: Send {
    fn step(&mut self, kind: &'static str, data: Value) -> impl Future<Output = laravel::Result<()>> + Send;
}

/// Answers a question from the user's own bookmarks and hands each step to `steps`: "tool" when
/// the assistant starts a search, "delta" for each piece of text, then "done" with the whole
/// answer, its sources and the conversation id, or "error". Text written before a tool call is
/// thrown away, like the page does on a "tool" event, so the answer is what the model wrote after
/// its last search. An error from `steps` stops the steps and is returned.
pub async fn stream(
    user: &User,
    question: String,
    conversation_id: Option<String>,
    steps: &mut impl Steps,
) -> laravel::Result<()> {
    let user_id = user.id;
    let mut events = (BookmarkAssistant { user_id }).for_user(user).conversation(conversation_id).prompt(question).stream();

    let mut answer = String::new();
    let mut conversation_id = None;
    while let Some(event) = events.next().await {
        match event {
            Ok(AiEvent::TextDelta { delta, .. }) => {
                answer.push_str(&delta);
                steps.step("delta", json!({ "text": delta })).await?;
            }
            Ok(AiEvent::ToolCall(call)) => {
                answer.clear();
                steps.step("tool", json!({ "name": call.name })).await?;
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
                return steps.step("error", json!({ "message": FAILED })).await;
            }
        }
    }

    let answer = answer.trim().to_owned();
    if answer.is_empty() {
        return steps.step("error", json!({ "message": EMPTY })).await;
    }
    let sources = sources(user_id, &answer).await?;
    steps.step("done", json!({ "answer": answer, "sources": sources, "conversation_id": conversation_id })).await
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
