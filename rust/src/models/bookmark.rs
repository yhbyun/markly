use laravel::model::{BelongsTo, BelongsToMany, Faker, IntoCreate, create, factory, model};
use laravel::time::Timestamp;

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
