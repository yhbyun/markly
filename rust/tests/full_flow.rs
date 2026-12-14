//! The whole user story in one test, with every outside dependency faked except the egress proxy.

use app::models::User;
use laravel::http::client;
use laravel::process::{self, Invocation};
use laravel::storage;
use laravel::testing::prelude::*;

const FAKE_JPEG: &[u8] = b"\xFF\xD8\xFF\xE0fake-jpeg";

/// `sync` runs the screenshot job inside the request, after the transaction commits. CHROMIUM_PATH must
/// name an executable; the process fake answers before it runs...
fn app() -> Application {
    app::testing::configure()
        .with_env("QUEUE_CONNECTION", "sync")
        .with_env("CHROMIUM_PATH", "/bin/sh")
        .create()
}

#[laravel::test(app = app)]
async fn sign_up_save_a_page_get_its_screenshot_and_share_it(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let _http = client::fake().with(
        "example.com/*",
        client::response()
            .header("content-type", "text/html; charset=utf-8")
            .body(r#"<title>Example Page</title><meta name="description" content="A page">"#),
    );
    let processes = process::fake().with("*", |run: &Invocation| {
        for arg in run.arguments() {
            if let Some(path) = arg.to_str().and_then(|arg| arg.strip_prefix("--screenshot=")) {
                std::fs::write(path, FAKE_JPEG).unwrap();
            }
        }
        process::result()
    });

    // Sign up...
    app.post("/signup")
        .form([("email", "reader@example.com"), ("password", "secret-pass"), ("name", "Reader")])
        .await
        .assert_redirect_to("/")
        .assert_authenticated();
    let user = User::first_where(User::email.eq("reader@example.com")).await?.expect("user");

    // Save a page without a title: the title comes from the page, the screenshot from the job...
    let saved = app
        .post("/api/bookmarks")
        .acting_as(&user)
        .json(json!({ "url": "https://example.com/post", "tags": ["Rust", "rust"] }))
        .await
        .assert_created()
        .assert_json(json!({ "title": "Example Page", "description": "A page", "tags": ["rust"] }))
        .json();
    let id = saved["id"].as_u64().unwrap();
    processes.assert_ran_where(|run| run.arguments().iter().any(|arg| arg == "https://example.com/post"));

    let shown = app.get(&format!("/api/bookmarks/{id}")).acting_as(&user).await.assert_ok().json();
    assert_eq!(shown["thumbnailStatus"], "ready");
    let thumbnail = shown["thumbnailUrl"].as_str().unwrap().to_owned();
    disk.assert_exists(thumbnail.trim_start_matches('/')).await;
    app.get(&thumbnail).await.assert_ok().assert_header("content-type", "image/jpeg");

    // Share it; a visitor who isn't logged in sees it...
    let shared = app
        .patch(&format!("/api/bookmarks/{id}"))
        .acting_as(&user)
        .json(json!({ "isPublic": true }))
        .await
        .assert_ok()
        .json();
    app.get(shared["shareUrl"].as_str().unwrap())
        .await
        .assert_ok()
        .assert_inertia()
        .component("SharedBookmark")
        .equals("bookmark.title", "Example Page")
        .equals("owner.name", "Reader");

    Ok(())
}
