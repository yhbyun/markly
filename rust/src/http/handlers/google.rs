use laravel::auth::Auth;
use laravel::auth::social::{self, Provider};
use laravel::model::{create, update};
use laravel::prelude::*;
use laravel::validation::InvalidInput;

use crate::http::handlers::{dashboard, sessions};
use crate::models::User;

pub async fn redirect() -> laravel::Result<Redirect> {
    social::redirect(Provider::GOOGLE)
}

pub async fn callback(auth: Auth<User>) -> laravel::Result<Redirect> {
    // Cancelled consent goes back to the form; a bad state (403) or a Google failure (502) propagates...
    let profile = match social::user(Provider::GOOGLE).await {
        Ok(profile) => profile,
        Err(social::Error::Denied) => return Ok(failed("Google 로그인이 취소되었습니다")),
        Err(error) => return Err(error.into()),
    };

    let Some(user) = find_or_create(&profile).await? else {
        return Ok(failed("Google 계정의 이메일이 인증되지 않았습니다. 이메일로 로그인하거나 가입해주세요"));
    };

    auth.login(&user).remember(true).await?;

    Ok(Redirect::intended(dashboard::show, ()))
}

/// Matches the Google account first, then a verified email; never an unverified one...
async fn find_or_create(profile: &social::User) -> laravel::Result<Option<User>> {
    if let Some(user) = User::first_where(User::google_id.eq(&profile.id)).await? {
        return Ok(Some(user));
    }

    let Some(email) = profile.verified_email() else {
        return Ok(None);
    };
    let email = email.to_lowercase();

    let Some(mut user) = User::first_where(User::email.eq(&email)).await? else {
        let user = create!(User {
            email: &email,
            name: profile.name.as_deref(),
            avatar_url: profile.avatar.as_deref(),
            google_id: &profile.id,
            email_verified_at: laravel::now(),
        })
        .await?;

        return Ok(Some(user));
    };

    // We never verified this address: whoever signed up with it may not own it, so their password
    // goes, and with it every session and remember cookie made with that password...
    if user.email_verified_at.is_none() {
        update!(user { password: None, email_verified_at: laravel::now() }).await?;
    }
    update!(user { google_id: &profile.id }).await?;
    if user.name.is_none() {
        update!(user { name: profile.name.as_deref() }).await?;
    }
    if user.avatar_url.is_none() {
        update!(user { avatar_url: profile.avatar.as_deref() }).await?;
    }

    Ok(Some(user))
}

fn failed(message: &str) -> Redirect {
    let mut errors = InvalidInput::new();
    errors.add("email", message);

    redirect!(sessions::create).with_errors(errors)
}
