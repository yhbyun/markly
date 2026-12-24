use laravel::testing::prelude::*;

#[laravel::test]
async fn the_login_page_renders_the_shared_frontend(app: Application) {
    app.get("/login")
        .await
        .assert_ok()
        .assert_inertia()
        .component("Login")
        .equals("name", "Markly")
        .equals("auth.user", serde_json::Value::Null)
        .equals("googleLogin", false);
}

#[laravel::test]
async fn the_home_page_sends_guests_to_login(app: Application) {
    app.get("/").await.assert_redirect_to("/login");
}
