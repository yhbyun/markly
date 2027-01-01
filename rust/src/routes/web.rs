use laravel::auth::{Authenticate, RedirectIfAuthenticated};
use laravel::http::middleware::{Throttle, ValidateSignature};
use laravel::prelude::*;

use crate::http::handlers::{analyses, asks, bookmarks, dashboard, digests, favorites, google, page_meta, registrations, screenshots, sessions, shares, slack_hooks, tags, thumbnails};

pub fn routes(route: &mut Router) {
    route.middleware(RedirectIfAuthenticated).group(|route| {
        route.get("/login", sessions::create);
        route.get("/signup", registrations::create);
        route.get("/auth/google/redirect", google::redirect);
        route.get("/auth/google/callback", google::callback);

        // Only the credential-checking endpoints are throttled, per IP...
        route
            .middleware(Throttle::per_minute(20).bucket("auth"))
            .group(|route| {
                route.post("/login", sessions::store);
                route.post("/signup", registrations::store);
            });
    });

    route.middleware(Authenticate).group(|route| {
        route.get("/", dashboard::show);
        route.post("/logout", sessions::destroy);

        // JSON API for the dashboard, on the same session and CSRF protection as the pages...
        route.prefix("/api").group(|route| {
            route.get("/bookmarks", bookmarks::index);
            route
                .post("/bookmarks", bookmarks::store)
                .middleware(Throttle::per_minute(60).bucket("bookmarks"));
            route.get("/bookmarks/{bookmark}", bookmarks::show);
            route.patch("/bookmarks/{bookmark}", bookmarks::update);
            route.delete("/bookmarks/{bookmark}", bookmarks::destroy);
            route.post("/bookmarks/{bookmark}/favorite", favorites::store);
            route
                .post("/bookmarks/{bookmark}/screenshot", screenshots::store)
                .middleware(Throttle::per_minute(10).bucket("screenshots"));
            // Each analysis is two paid model calls, made by a queue worker.
            route
                .post("/bookmarks/{bookmark}/analysis", analyses::store)
                .middleware(Throttle::per_minute(10).bucket("analyses"));
            route.delete("/bookmarks/{bookmark}/suggested-tags", analyses::destroy_suggestions);
            // One question is up to five model calls.
            route
                .post("/ask", asks::store)
                .middleware(Throttle::per_minute(10).bucket("asks"));
            route
                .post("/ask/queued", asks::queue)
                .middleware(Throttle::per_minute(10).bucket("asks"));
            route.get("/ai/usage", asks::usage);
            route.patch("/digest", digests::update);
            route.put("/slack", slack_hooks::update);
            route.delete("/slack", slack_hooks::destroy);
            route
                .post("/slack/test", slack_hooks::test)
                .middleware(Throttle::per_minute(5).bucket("slack-test"));
            route.get("/tags", tags::index);
            route
                .post("/meta", page_meta::store)
                .middleware(Throttle::per_minute(30).bucket("meta"));
        });
    });

    // The unsubscribe link in the digest mail works signed out; the signature stands in for a login.
    route
        .middleware((ValidateSignature, Throttle::per_minute(20).bucket("digest")))
        .group(|route| {
            route.get("/digest/unsubscribe/{user}", digests::show);
            route.post("/digest/unsubscribe/{user}", digests::destroy);
        });

    route.get("/s/{token}", shares::show);
    route.get("/thumbnails/{file}", thumbnails::show);

    route.fallback(async || laravel::abort(404));
}
