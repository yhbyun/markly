use laravel::model::{BelongsTo, BelongsToMany, Faker, IntoCreate, create, factory, model};

use crate::models::{Bookmark, User};

#[model]
pub struct Tag {
    pub id: u64,
    pub user_id: u64,
    pub name: String,

    #[belongs_to]
    pub user: BelongsTo<User>,
    #[belongs_to_many]
    pub bookmarks: BelongsToMany<Bookmark>,
}

#[factory(Tag)]
pub struct TagFactory;

impl TagFactory {
    fn definition(fake: &mut Faker) -> impl IntoCreate<Tag> {
        create!(Tag {
            user: User::factory(),
            name: fake.unique().word(),
        })
    }
}
