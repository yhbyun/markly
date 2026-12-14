use laravel::inertia::{self, Props, props};
use laravel::prelude::*;
use serde_json::json;

use crate::config::services::Markly;
use crate::models::User;

pub struct HandleInertiaRequests;

// Matches SharedProps in resources/js/types.ts...
impl inertia::Middleware for HandleInertiaRequests {
    async fn share(&self, request: &Request) -> laravel::Result<Props> {
        let user: Option<User> = request.user().await?;

        Ok(props! {
            name => laravel::config().app.name.clone(),
            auth => json!({ "user": user.map(|user| user.summary()) }),
            googleLogin => laravel::config().section::<Markly>().google_login(),
        })
    }

    fn error_page(&self) -> Option<&str> {
        Some("Error")
    }
}
