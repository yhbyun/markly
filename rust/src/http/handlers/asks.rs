use laravel::ai::Agent;
use laravel::prelude::*;
use serde::Serialize;

use crate::ai::BookmarkAssistant;
use crate::models::{Bookmark, User};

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

/// Answers a question from the signed-in user's own bookmarks. The agent carries the user's id,
/// and its tools read it from there. Without a conversation id the question starts a conversation
/// owned by the user; with one it continues it, and `for_user` checks that the user owns it.
pub async fn store(Authenticated(user): Authenticated<User>, Valid(form): Valid<Question>) -> laravel::Result<Json<Answer>> {
    let result = (BookmarkAssistant { user_id: user.id })
        .for_user(&user)
        .conversation(form.conversation_id)
        .prompt(form.question)
        .await;
    let (answer, conversation_id) = match result {
        Ok(response) => (response.output.trim().to_owned(), response.conversation_id),
        Err(error) if error.status() == 404 => {
            laravel::abort!(404, "대화를 찾을 수 없습니다. 새 대화로 다시 물어봐주세요");
        }
        Err(error) => {
            tracing::error!(%error, "ask failed");
            laravel::abort!(502, "AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요");
        }
    };
    if answer.is_empty() {
        // The model can end on a tool call or an empty turn; there is nothing to show.
        laravel::abort!(502, "AI가 답을 마무리하지 못했습니다. 질문을 바꿔 다시 시도해주세요");
    }

    let sources = sources(user.id, &answer).await?;
    Ok(Json(Answer { answer, sources, conversation_id }))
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
