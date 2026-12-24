use app::models::User;
use laravel::http::client;
use laravel::testing::prelude::*;

async fn user() -> laravel::Result<User> {
    User::factory().create().await
}

#[laravel::test]
async fn it_reads_a_page_and_decodes_its_charset(app: Application) -> laravel::Result<()> {
    let (euc_kr, _, _) = encoding_rs::EUC_KR.encode(r#"<title>한글 제목</title><meta name="description" content="설명">"#);
    let _http = client::fake().with(
        "example.com/*",
        client::response().header("content-type", "text/html; charset=euc-kr").body(euc_kr.to_vec()),
    );

    app.post("/api/meta")
        .acting_as(&user().await?)
        .json(json!({ "url": "https://example.com/post" }))
        .await
        .assert_ok()
        .assert_exact_json(json!({
            "url": "https://example.com/post",
            "title": "한글 제목",
            "description": "설명",
            "thumbnailUrl": null,
            "faviconUrl": "https://example.com/favicon.ico",
        }));

    Ok(())
}

#[laravel::test]
async fn redirects_are_followed_and_each_hop_is_checked(app: Application) -> laravel::Result<()> {
    let user = user().await?;
    let _http = client::fake()
        .with("example.com/start", client::response().status(302).header("location", "/final"))
        .with(
            "example.com/final",
            client::response().header("content-type", "text/html").body("<title>Final</title>"),
        )
        .with(
            "example.com/evil",
            client::response().status(301).header("location", "http://169.254.169.254/latest/meta-data/"),
        );

    app.post("/api/meta")
        .acting_as(&user)
        .json(json!({ "url": "https://example.com/start" }))
        .await
        .assert_json(json!({ "url": "https://example.com/final", "title": "Final" }));
    app.post("/api/meta")
        .acting_as(&user)
        .json(json!({ "url": "https://example.com/evil" }))
        .await
        .assert_status(400)
        .assert_json(json!({ "message": "허용되지 않는 URL입니다" }));

    Ok(())
}

#[laravel::test]
async fn too_many_redirects_and_error_statuses_fail(app: Application) -> laravel::Result<()> {
    let user = user().await?;
    let _http = client::fake()
        .with("example.com/loop", client::response().status(302).header("location", "/loop"))
        .with("example.com/gone", 404);

    for path in ["loop", "gone"] {
        app.post("/api/meta")
            .acting_as(&user)
            .json(json!({ "url": format!("https://example.com/{path}") }))
            .await
            .assert_status(400)
            .assert_json(json!({ "message": "페이지 정보를 가져오지 못했습니다" }));
    }

    Ok(())
}

#[laravel::test]
async fn internal_urls_are_refused_before_any_request(app: Application) -> laravel::Result<()> {
    let http = client::fake();

    for url in ["http://127.0.0.1/admin", "http://2130706433/", "http://[::ffff:127.0.0.1]/", "http://localhost/"] {
        app.post("/api/meta")
            .acting_as(&user().await?)
            .json(json!({ "url": url }))
            .await
            .assert_status(400)
            .assert_json(json!({ "message": "허용되지 않는 URL입니다" }));
    }
    http.assert_nothing_sent();

    Ok(())
}

#[laravel::test]
async fn a_bookmark_without_a_title_takes_it_from_the_page(app: Application) -> laravel::Result<()> {
    let _http = client::fake().with(
        "example.com/*",
        client::response().header("content-type", "text/html").body(
            r#"<title>From the page</title><meta name="description" content="Page text"><link rel="icon" href="/i.png">"#,
        ),
    );

    app.post("/api/bookmarks")
        .acting_as(&user().await?)
        .json(json!({ "url": "https://example.com/a", "description": null }))
        .await
        .assert_created()
        .assert_json(json!({
            "title": "From the page",
            "description": null,
            "faviconUrl": "https://example.com/i.png",
        }));

    Ok(())
}

#[laravel::test]
async fn a_page_that_cannot_be_read_still_saves_the_bookmark(app: Application) -> laravel::Result<()> {
    let _http = client::fake().with("example.com/*", 500);

    app.post("/api/bookmarks")
        .acting_as(&user().await?)
        .json(json!({ "url": "https://example.com/down" }))
        .await
        .assert_created()
        .assert_json(json!({ "title": "https://example.com/down" }));

    Ok(())
}
