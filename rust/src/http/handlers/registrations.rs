use laravel::auth::Auth;
use laravel::hash::Password;
use laravel::inertia::{self, Page};
use laravel::model::create;
use laravel::prelude::*;

use crate::http::handlers::dashboard;
use crate::models::User;

#[laravel::input]
#[validate(anyone)]
pub struct SignUp {
    #[transform(lowercase)]
    #[validate(
        required.message("이메일을 입력해주세요"),
        email.message("올바른 이메일 형식이 아닙니다"),
        max_length(254).message("올바른 이메일 형식이 아닙니다"),
        unique(User::email).message("이미 가입된 이메일입니다"),
    )]
    email: String,
    #[validate(
        required.message("비밀번호를 입력해주세요"),
        password.message("비밀번호는 8자 이상이어야 합니다"),
    )]
    password: Password,
    #[validate(max_length(100).message("이름은 100자 이하로 입력해주세요"))]
    name: Option<String>,
}

pub async fn create() -> Page {
    inertia::render("Signup", ())
}

pub async fn store(auth: Auth<User>, Valid(form): Valid<SignUp>) -> laravel::Result<Redirect> {
    // create! hashes the password...
    let user = create!(User {
        email: &form.email,
        password: &form.password,
        name: form.name.as_deref(),
    })
    .await?;

    auth.login(&user).remember(true).await?;

    Ok(redirect!(dashboard::show))
}
