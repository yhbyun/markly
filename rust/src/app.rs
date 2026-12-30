use laravel::foundation::ApplicationBuilder;
use laravel::prelude::*;
use laravel::{Application, inertia, model};
use laravel::http::header::ACCEPT;
use laravel::validation::InvalidInput;
use serde_json::json;

use crate::config::services::Markly;
use crate::http::middleware::{HandleInertiaRequests, security_headers};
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
            errors.respond(|response, error, request| {
                // The API answers bad input with JSON even when the request asked for an event
                // stream, instead of the redirect back that a browser form would get...
                if let Some(invalid) = error.downcast_ref::<InvalidInput>()
                    && request.uri().path().starts_with("/api/")
                    && !request.expects_json()
                {
                    let body = json!({ "message": invalid.to_string(), "errors": invalid });
                    return (StatusCode::UNPROCESSABLE_ENTITY, Json(body)).into_response();
                }
                // The same for the other refusals before a stream starts: someone else's conversation
                // (404), the rate limit or a used-up AI budget (429).
                let wants_stream = request
                    .headers()
                    .get(ACCEPT)
                    .and_then(|v| v.to_str().ok())
                    .is_some_and(|v| v.contains("text/event-stream"));
                if response.status().is_client_error() && request.uri().path().starts_with("/api/") && wants_stream {
                    return (response.status(), Json(json!({ "message": error.to_string() }))).into_response();
                }
                if response.status() == StatusCode::NOT_FOUND
                    && request.wants_json()
                    && request.uri().path().starts_with("/api/bookmarks/")
                {
                    return (StatusCode::NOT_FOUND, Json(json!({ "message": "북마크를 찾을 수 없습니다" }))).into_response();
                }

                response
            });
        })
        .with_middleware(|middleware, config| {
            middleware.append(security_headers);
            // The TLS proxy in front of the web container, e.g. "*" or "10.0.0.0/8"...
            let proxies = config.section::<Markly>().trusted_proxies.clone();
            let proxies: Vec<String> = proxies.split(',').map(str::trim).filter(|p| !p.is_empty()).map(String::from).collect();
            if !proxies.is_empty() {
                middleware.trust_proxies(proxies);
            }
            middleware.web(|web| {
                web.append(inertia::middleware(HandleInertiaRequests));
            });
        })
}

pub fn create() -> Application {
    configure().create()
}
