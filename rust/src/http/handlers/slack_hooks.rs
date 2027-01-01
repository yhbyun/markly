//! The Slack dialog: paste an incoming webhook, send a test message, or disconnect.

use laravel::http::StatusCode;
use laravel::model::update;
use laravel::notification;
use laravel::prelude::*;
use laravel::validation::{Rule, Rules};
use serde_json::json;

use crate::config::services::Markly;
use crate::models::User;
use crate::notifications::SlackConnected;

#[laravel::input]
#[validate(authenticated, rules = Self::rules)]
pub struct Webhook {
    #[validate(required, max_length(255))]
    webhook_url: String,
}

impl Webhook {
    /// Only Slack's own host: the server posts to this URL, so any other host would let a user
    /// point Markly at an address inside the network. The prefix is config, so it's added here.
    async fn rules(&self, _request: &Request, rules: Rules) -> laravel::Result<Rules> {
        let prefix = laravel::config().section::<Markly>().slack_webhook_prefix.clone();
        let invalid = format!("{prefix} 로 시작하는 Slack webhook URL을 넣어주세요.");

        Ok(rules.field(
            "webhook_url",
            [Rule::url(["http", "https"]).message(&invalid), Rule::starts_with([prefix]).message(&invalid)],
        ))
    }
}

pub async fn update(Authenticated(mut user): Authenticated<User>, Valid(form): Valid<Webhook>) -> laravel::Result<Json<serde_json::Value>> {
    // The plain value: the Encrypted field encrypts what an update writes.
    update!(user { slack_webhook_url: &form.webhook_url }).await?;

    Ok(Json(json!({ "slackConnected": true })))
}

pub async fn destroy(Authenticated(mut user): Authenticated<User>) -> laravel::Result<Json<serde_json::Value>> {
    update!(user { slack_webhook_url: None::<String> }).await?;

    Ok(Json(json!({ "slackConnected": false })))
}

/// Sends now, not on the queue, so the dialog can say whether Slack took the message.
pub async fn test(Authenticated(user): Authenticated<User>) -> laravel::Result<StatusCode> {
    if user.slack_webhook_url.is_none() {
        laravel::abort!(409, "먼저 Slack webhook URL을 저장해주세요.");
    }

    if let Err(error) = notification::to(&user).send(SlackConnected).await {
        tracing::warn!(user = user.id, %error, "Slack test message failed");
        // 422, not 502: the URL the user saved is what's wrong, and the dialog shows 4xx messages.
        laravel::abort!(422, "Slack이 메시지를 받지 않았어요. webhook URL을 확인해주세요.");
    }

    Ok(StatusCode::NO_CONTENT)
}
