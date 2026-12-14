use laravel::testing::prelude::*;

/// Without `refresh_database`, which refuses to run in production; the login page needs no tables...
fn production() -> Application {
    app::configure()
        .for_testing(env!("CARGO_MANIFEST_DIR"))
        .with_envs([
            ("APP_ENV", "production"),
            ("APP_DEBUG", "false"),
            ("APP_URL", "http://localhost"),
            ("SESSION_DRIVER", "memory"),
            ("INERTIA_SSR", "false"),
        ])
        .create()
}

#[laravel::test]
async fn every_response_gets_the_basic_headers_but_no_csp_outside_production(app: Application) {
    app.get("/login")
        .await
        .assert_ok()
        .assert_header("x-frame-options", "SAMEORIGIN")
        .assert_header("x-content-type-options", "nosniff")
        .assert_header("referrer-policy", "strict-origin-when-cross-origin")
        .assert_header_missing("content-security-policy");
}

#[laravel::test(app = production)]
async fn production_sends_a_csp_without_upgrades_over_plain_http(app: Application) {
    let response = app.get("/login").await;
    response.assert_ok();
    let csp = response.header("content-security-policy").expect("a CSP");

    assert!(csp.contains("script-src 'self'"));
    assert!(!csp.contains("upgrade-insecure-requests"));
}

#[laravel::test(app = production)]
async fn production_over_https_upgrades_insecure_requests(app: Application) {
    let response = app.get("https://localhost/login").await;
    response.assert_ok();

    assert!(response.header("content-security-policy").expect("a CSP").ends_with("; upgrade-insecure-requests"));
}

#[laravel::test(app = production)]
async fn production_refuses_other_hosts(app: Application) {
    app.get("http://evil.example/login").await.assert_status(400);
}
