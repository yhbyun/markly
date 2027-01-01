use laravel::auth::{Authenticatable, RememberToken};
use laravel::hash::PasswordHash;
use laravel::mail::Address;
use laravel::notification::ReceivesMail;
use laravel::model::{Faker, HasMany, IntoCreate, create, factory, model};
use laravel::time::Timestamp;
use serde::Serialize;

use crate::models::{Bookmark, Tag};

#[model]
#[derive(Authenticatable)]
pub struct User {
    pub id: u64,
    pub name: Option<String>,
    pub email: String,
    pub email_verified_at: Option<Timestamp>,
    #[serde(skip)]
    pub password: Option<PasswordHash>,
    pub avatar_url: Option<String>,
    #[serde(skip)]
    pub google_id: Option<String>,
    #[serde(skip)]
    pub remember_token: Option<RememberToken>,
    /// Whether the Monday digest mail is on. `#[default]`: create! may leave it out and the
    /// column's default (true) applies.
    #[default]
    pub weekly_digest: bool,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,

    #[has_many]
    pub bookmarks: HasMany<Bookmark>,
    #[has_many]
    pub tags: HasMany<Tag>,
}

/// The user as the frontend sees it (SharedProps.auth.user)...
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct UserSummary {
    pub id: u64,
    pub email: String,
    pub name: Option<String>,
    pub avatar_url: Option<String>,
    pub weekly_digest: bool,
}

impl User {
    pub fn summary(&self) -> UserSummary {
        UserSummary {
            id: self.id,
            email: self.email.clone(),
            name: self.name.clone(),
            avatar_url: self.avatar_url.clone(),
            weekly_digest: self.weekly_digest,
        }
    }
}

/// Where notifications mail goes.
impl ReceivesMail for User {
    fn mail_address(&self) -> Option<Address> {
        let address = Address::new(&self.email);
        Some(match &self.name {
            Some(name) => address.with_name(name),
            None => address,
        })
    }
}

#[factory(User)]
pub struct UserFactory;

impl UserFactory {
    fn definition(fake: &mut Faker) -> impl IntoCreate<User> {
        create!(User {
            name: fake.name(),
            email: fake.unique().email(),
            email_verified_at: laravel::now(),
            password: "password",
        })
    }

    pub fn unverified(self) -> Self {
        self.state(|user, _| user.email_verified_at(None::<Timestamp>))
    }
}
