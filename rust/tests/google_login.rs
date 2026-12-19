use app::models::User;
use laravel::auth::social::{self, Provider};
use laravel::testing::prelude::*;

fn google_person(verified: bool) -> social::FakeUser {
    let user = social::User::fake("g-123").name("Google Person");

    if verified {
        user.verified_email("person@gmail.com")
    } else {
        user.unverified_email("person@gmail.com")
    }
}

#[laravel::test]
async fn the_redirect_goes_to_google(app: Application) {
    let social = social::fake().with(Provider::GOOGLE, google_person(true));

    app.get("/auth/google/redirect").await.assert_redirect();

    social.assert_redirected(Provider::GOOGLE);
}

#[laravel::test]
async fn a_new_google_user_gets_an_account_without_a_password(app: Application) -> laravel::Result<()> {
    let _social = social::fake().with(Provider::GOOGLE, google_person(true));

    app.get("/auth/google/callback").await.assert_redirect_to("/").assert_authenticated();

    let user = User::first_where(User::email.eq("person@gmail.com")).await?.expect("user");
    assert!(user.password.is_none());
    assert_eq!(user.google_id.as_deref(), Some("g-123"));
    assert!(user.email_verified_at.is_some());

    Ok(())
}

#[laravel::test]
async fn a_verified_google_email_links_the_account_and_drops_an_unverified_password(
    app: Application,
) -> laravel::Result<()> {
    let existing = User::factory()
        .unverified()
        .create()
        .email("person@gmail.com")
        .name("Kept")
        .await?;
    let _social = social::fake().with(Provider::GOOGLE, google_person(true));

    app.get("/auth/google/callback").await.assert_redirect_to("/");

    let linked = User::find_or_fail(existing.id).await?;
    assert_eq!(linked.google_id.as_deref(), Some("g-123"));
    assert_eq!(linked.name.as_deref(), Some("Kept"));
    // Whoever set that password never proved they own the address...
    assert!(linked.password.is_none());
    assert!(linked.email_verified_at.is_some());
    app.assert_database_count("users", 1).await;

    Ok(())
}

#[laravel::test]
async fn a_verified_account_keeps_its_password_when_linked(app: Application) -> laravel::Result<()> {
    let existing = User::factory().create().email("person@gmail.com").await?;
    let _social = social::fake().with(Provider::GOOGLE, google_person(true));

    app.get("/auth/google/callback").await.assert_redirect_to("/");

    assert!(User::find_or_fail(existing.id).await?.password.is_some());

    Ok(())
}

#[laravel::test]
async fn an_unverified_google_email_never_takes_over_an_account(app: Application) -> laravel::Result<()> {
    let existing = User::factory().create().email("person@gmail.com").await?;
    let _social = social::fake().with(Provider::GOOGLE, google_person(false));

    app.get("/auth/google/callback")
        .await
        .assert_redirect_to("/login")
        .assert_invalid(&["email"])
        .assert_guest();

    assert!(User::find_or_fail(existing.id).await?.google_id.is_none());

    Ok(())
}

#[laravel::test]
async fn an_unverified_google_email_gets_no_account(app: Application) {
    let _social = social::fake().with(Provider::GOOGLE, google_person(false));

    app.get("/auth/google/callback")
        .await
        .assert_redirect_to("/login")
        .assert_invalid_messages(&[("email", "Google 계정의 이메일이 인증되지 않았습니다. 이메일로 로그인하거나 가입해주세요")])
        .assert_guest();

    app.assert_database_count("users", 0).await;
}

#[laravel::test]
async fn cancelling_at_google_goes_back_to_login(app: Application) {
    let _social = social::fake().denied(Provider::GOOGLE);

    app.get("/auth/google/callback")
        .await
        .assert_redirect_to("/login")
        .assert_invalid(&["email"]);
}

fn app_with_google() -> Application {
    app::testing::configure()
        .with_envs([("GOOGLE_CLIENT_ID", "id"), ("GOOGLE_CLIENT_SECRET", "secret")])
        .create()
}

#[laravel::test(app = app_with_google)]
async fn the_login_page_shows_the_google_button_when_configured(app: Application) {
    app.get("/login").await.assert_inertia().equals("googleLogin", true);
}
