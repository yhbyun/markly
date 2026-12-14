use app::models::User;
use laravel::testing::prelude::*;

#[laravel::test]
async fn guests_are_sent_to_login(app: Application) {
    app.get("/").await.assert_redirect_to("/login");
}

#[laravel::test]
async fn a_user_signs_up_and_lands_on_the_dashboard(app: Application) -> laravel::Result<()> {
    let response = app
        .post("/signup")
        .form([("email", " Me@Example.com "), ("password", "secret-pass"), ("name", " ")])
        .await;
    response.assert_redirect_to("/").assert_authenticated();

    let user = User::first_where(User::email.eq("me@example.com")).await?.expect("user");
    assert_eq!(user.name, None);

    app.get("/")
        .acting_as(&user)
        .await
        .assert_inertia()
        .component("Dashboard")
        .equals("auth.user.email", "me@example.com");

    Ok(())
}

#[laravel::test]
async fn signup_rejects_a_taken_email_and_a_short_password(app: Application) -> laravel::Result<()> {
    User::factory().create().email("me@example.com").await?;

    app.post("/signup")
        .from("/signup")
        .form([("email", "ME@example.com"), ("password", "short")])
        .await
        .assert_redirect_back_with_errors(&["email", "password"])
        .assert_invalid_messages(&[
            ("email", "이미 가입된 이메일입니다"),
            ("password", "비밀번호는 8자 이상이어야 합니다"),
        ]);

    Ok(())
}

#[laravel::test]
async fn a_user_logs_in_with_email_and_password(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().email("me@example.com").await?;

    app.post("/login")
        .form([("email", "ME@example.com"), ("password", "password")])
        .await
        .assert_redirect_to("/")
        .assert_authenticated_as(&user);

    Ok(())
}

#[laravel::test]
async fn a_wrong_password_and_a_google_only_account_fail_the_same_way(app: Application) -> laravel::Result<()> {
    User::factory().create().email("me@example.com").await?;
    let mut google_only = User::factory().create().email("g@example.com").await?;
    laravel::model::update!(google_only { password: None, google_id: "1" }).await?;

    for (email, password) in [("me@example.com", "wrong-pass"), ("g@example.com", "anything")] {
        app.post("/login")
            .from("/login")
            .form([("email", email), ("password", password)])
            .await
            .assert_invalid_messages(&[("email", "이메일 또는 비밀번호가 올바르지 않습니다")])
            .assert_guest();
    }

    Ok(())
}

#[laravel::test]
async fn logging_out_ends_the_session(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.post("/logout")
        .acting_as(&user)
        .await
        .assert_redirect_to("/login")
        .assert_guest();

    Ok(())
}

#[laravel::test]
async fn logged_in_users_skip_the_login_page(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.get("/login").acting_as(&user).await.assert_redirect_to("/");

    Ok(())
}

#[laravel::test]
async fn login_attempts_are_throttled(app: Application) {
    let wrong = [("email", "me@example.com"), ("password", "wrong-pass")];

    for _ in 0..20 {
        app.post("/login").form(wrong).await;
    }

    app.post("/login").form(wrong).await.assert_status(429);
}
