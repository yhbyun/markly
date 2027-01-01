use laravel::http::StatusCode;
use laravel::inertia::{self, Page, props};
use laravel::model::update;
use laravel::prelude::*;
use serde_json::json;

use crate::models::User;

#[laravel::input]
#[validate(authenticated)]
pub struct Setting {
    #[validate(required)]
    enabled: Option<bool>,
}

/// The switch in the user menu.
pub async fn update(Authenticated(mut user): Authenticated<User>, Valid(form): Valid<Setting>) -> laravel::Result<Json<serde_json::Value>> {
    let enabled = form.enabled.unwrap_or(true);
    update!(user { weekly_digest: enabled }).await?;

    Ok(Json(json!({ "weeklyDigest": user.weekly_digest })))
}

/// The link in the mail. It only asks: mail scanners open links to check them, and a GET that
/// unsubscribed would turn the digest off before the user read it.
pub async fn show(user: User) -> laravel::Result<Page> {
    Ok(inertia::render("Unsubscribe", props! { email => user.email.clone(), unsubscribed => !user.weekly_digest }))
}

/// The button on that page posts to the same signed URL.
pub async fn destroy(mut user: User) -> laravel::Result<StatusCode> {
    update!(user { weekly_digest: false }).await?;

    Ok(StatusCode::NO_CONTENT)
}
