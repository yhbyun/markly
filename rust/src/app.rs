use laravel::foundation::ApplicationBuilder;
use laravel::prelude::*;
use laravel::{Application, inertia, model};
use serde_json::json;

use crate::http::middleware::HandleInertiaRequests;
use crate::models::User;
use crate::routes;
use crate::support::fetch::{Fetcher, Policy};

laravel::db::migrations!(fn migrations = "database/migrations");

pub fn configure() -> ApplicationBuilder {
    Application::configure()
        .with_migrations(migrations())
        .with_schema(laravel::db::schema!("database/schema"))
        .with_auth(|auth, _| {
            auth.session::<model::Users<User>>();
        })
        .with_routing(|routing, _| {
            routing
                .web(routes::web::routes)
                .api(routes::api::routes)
                .channels(routes::channels::routes)
                .health("/up");
        })
        .with_services(|app| {
            app.instance(Fetcher::new(Policy::default()));
        })
        .with_errors(|errors, _| {
            // An unknown id and someone else's bookmark get the same words, which the dashboard shows...
            errors.respond(|response, _error, request| {
                if response.status() == StatusCode::NOT_FOUND
                    && request.wants_json()
                    && request.uri().path().starts_with("/api/bookmarks/")
                {
                    return (StatusCode::NOT_FOUND, Json(json!({ "message": "북마크를 찾을 수 없습니다" }))).into_response();
                }

                response
            });
        })
        .with_middleware(|middleware, _| {
            middleware.web(|web| {
                web.append(inertia::middleware(HandleInertiaRequests));
            });
        })
}

pub fn create() -> Application {
    configure().create()
}
