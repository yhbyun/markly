use laravel::auth::{Authenticate, RedirectIfAuthenticated};
use laravel::http::middleware::Throttle;
use laravel::prelude::*;

use crate::http::handlers::{dashboard, google, registrations, sessions};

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
    });

    route.fallback(async || laravel::abort(404));
}
