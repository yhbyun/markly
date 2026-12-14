use laravel::auth::{Access, policy};
use laravel::model::{BelongsTo, BelongsToMany, Faker, IntoCreate, create, factory, model, update};
use laravel::time::Timestamp;
use serde::Serialize;

use crate::jobs::CaptureScreenshot;
use crate::models::{Tag, User};

#[model]
pub struct Bookmark {
    pub id: u64,
    pub user_id: u64,
    pub url: String,
    pub title: String,
    pub description: Option<String>,
    pub favicon_url: Option<String>,
    #[default]
    pub thumbnail_status: String,
    pub thumbnail_path: Option<String>,
    #[default]
    pub is_favorite: bool,
    #[default]
    pub is_public: bool,
    #[serde(skip)]
    pub share_token: Option<String>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,

    #[belongs_to]
    pub user: BelongsTo<User>,
    #[belongs_to_many]
    pub tags: BelongsToMany<Tag>,
}

/// A bookmark as the frontend reads it (Bookmark in resources/js/api.ts)...
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct BookmarkResource {
    pub id: u64,
    pub url: String,
    pub title: String,
    pub description: Option<String>,
    pub thumbnail_url: Option<String>,
    pub thumbnail_status: String,
    pub favicon_url: Option<String>,
    pub tags: Vec<String>,
    pub is_favorite: bool,
    pub is_public: bool,
    pub share_url: Option<String>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}

impl Bookmark {
    /// Needs the tags loaded (`.with(Bookmark::tags)`)...
    pub fn resource(&self) -> BookmarkResource {
        BookmarkResource {
            id: self.id,
            url: self.url.clone(),
            title: self.title.clone(),
            description: self.description.clone(),
            thumbnail_url: self.thumbnail_path.as_ref().map(|path| format!("/{path}")),
            thumbnail_status: self.thumbnail_status.clone(),
            favicon_url: self.favicon_url.clone(),
            tags: self.tags.iter().map(|tag| tag.name.clone()).collect(),
            is_favorite: self.is_favorite,
            is_public: self.is_public,
            share_url: None,
            created_at: self.created_at,
            updated_at: self.updated_at,
        }
    }
}

impl Bookmark {
    /// Marks the thumbnail pending and queues a screenshot of the current URL. Inside a transaction,
    /// the job is pushed once the transaction commits...
    pub async fn queue_screenshot(&mut self) -> laravel::Result<()> {
        update!(self { thumbnail_status: "pending" }).await?;
        CaptureScreenshot { bookmark_id: self.id, url: self.url.clone() }.dispatch().await?;

        Ok(())
    }
}

pub struct BookmarkPolicy;

#[policy]
impl BookmarkPolicy {
    /// Someone else's bookmark answers 404, like a missing one: a 403 would tell the caller the id exists...
    pub fn manage(user: &User, bookmark: &Bookmark) -> Access {
        if user.id == bookmark.user_id {
            Access::allow()
        } else {
            Access::deny_as_not_found()
        }
    }
}

#[factory(Bookmark)]
pub struct BookmarkFactory;

impl BookmarkFactory {
    fn definition(fake: &mut Faker) -> impl IntoCreate<Bookmark> {
        create!(Bookmark {
            user: User::factory(),
            url: fake.url(),
            title: fake.sentence(),
        })
    }

    pub fn favorite(self) -> Self {
        self.state(|bookmark, _| bookmark.is_favorite(true))
    }
}
