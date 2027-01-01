use laravel::auth::{Access, policy};
use laravel::model::{BelongsTo, BelongsToMany, Changes, Faker, IntoCreate, create, factory, model, update};
use laravel::db;
use laravel::search::Searchable;
use laravel::storage;
use laravel::time::Timestamp;
use serde::Serialize;

use crate::jobs::{AnalyzeBookmark, CaptureScreenshot};
use crate::support::ai_budget;
use crate::models::{Tag, User};

/// Searchable: the marks pick the text the index holds, heaviest first, and the filters every
/// search uses. The owner is a filter on every search, so no one finds another user's bookmarks.
/// Laravel also embeds each bookmark, so a search finds it by meaning: the AI SDK embeds with
/// `AI_EMBEDDINGS_PROVIDER` (Ollama here; Anthropic has no embeddings API), and
/// paraphrase-multilingual returns 768 dimensions.
#[model(searchable(embedding(dimensions = 768)))]
pub struct Bookmark {
    pub id: u64,
    #[search(filterable)]
    pub user_id: u64,
    #[search]
    pub url: String,
    #[search(weight = 3)]
    pub title: String,
    #[search(weight = 2)]
    pub description: Option<String>,
    pub favicon_url: Option<String>,
    #[default]
    pub thumbnail_status: String,
    pub thumbnail_path: Option<String>,
    #[default]
    #[search(filterable)]
    pub is_favorite: bool,
    #[default]
    pub is_public: bool,
    #[serde(skip)]
    pub share_token: Option<String>,
    #[search(weight = 2)]
    pub summary: Option<String>,
    pub summarized_at: Option<Timestamp>,
    #[default]
    pub ai_status: String,
    /// `None` until an analysis has run (or after the chips were closed).
    pub suggested_tags: Option<db::Json<Vec<String>>>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,

    #[belongs_to]
    pub user: BelongsTo<User>,
    #[belongs_to_many]
    pub tags: BelongsToMany<Tag>,
}

impl Searchable for Bookmark {
    /// What the page is about, without the URL, which only stands in when there is nothing else.
    fn embedding_input(&self) -> Option<String> {
        let parts: Vec<&str> = [Some(&self.title), self.description.as_ref(), self.summary.as_ref()]
            .into_iter()
            .flatten()
            .map(String::as_str)
            .filter(|text| !text.trim().is_empty())
            .collect();
        if parts.is_empty() {
            return Some(self.url.clone());
        }

        Some(parts.join("\n\n"))
    }

    /// With an embedding input Laravel can't see which columns the document reads, so without
    /// this every update (a screenshot, an AI status) would sync and embed the bookmark again.
    fn needs_reindex(&self, changes: &Changes<Self>) -> bool {
        changes.has(Self::url)
            || changes.has(Self::title)
            || changes.has(Self::description)
            || changes.has(Self::summary)
            || changes.has(Self::is_favorite)
            || changes.has(Self::user_id)
    }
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
    pub summary: Option<String>,
    pub summarized_at: Option<Timestamp>,
    pub ai_status: String,
    pub suggested_tags: Vec<String>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}

impl Bookmark {
    /// Needs the tags loaded (`.with(Bookmark::tags)`)...
    pub fn resource(&self) -> BookmarkResource {
        let tags: Vec<String> = self.tags.iter().map(|tag| tag.name.clone()).collect();
        // A suggestion the user has since added as a tag is no longer a suggestion.
        let suggested_tags = self
            .suggested_tags
            .as_ref()
            .map(|json| json.0.iter().filter(|name| !tags.contains(name)).cloned().collect())
            .unwrap_or_default();
        BookmarkResource {
            id: self.id,
            url: self.url.clone(),
            title: self.title.clone(),
            description: self.description.clone(),
            thumbnail_url: self.thumbnail_path.as_ref().map(|path| format!("/{path}")),
            thumbnail_status: self.thumbnail_status.clone(),
            favicon_url: self.favicon_url.clone(),
            tags,
            is_favorite: self.is_favorite,
            is_public: self.is_public,
            share_url: self.share_token.as_ref().filter(|_| self.is_public).map(|token| format!("/s/{token}")),
            summary: self.summary.clone(),
            summarized_at: self.summarized_at,
            ai_status: self.ai_status.clone(),
            suggested_tags,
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

    /// Marks the AI results pending and queues a summary and tag suggestions for the current URL.
    /// The old results stay visible until the new ones arrive. Returns false, and queues nothing,
    /// when the owner has used up their AI budget.
    pub async fn queue_analysis(&mut self) -> laravel::Result<bool> {
        if ai_budget::exceeded(self.user_id).await? {
            return Ok(false);
        }
        update!(self { ai_status: "pending" }).await?;
        AnalyzeBookmark { bookmark_id: self.id, url: self.url.clone() }.dispatch().await?;
        Ok(true)
    }
}

/// What a share page shows (PublicBookmark in resources/js/api.ts): no id, favorite flag or share URL...
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct PublicBookmark {
    pub url: String,
    pub title: String,
    pub description: Option<String>,
    pub thumbnail_url: Option<String>,
    pub thumbnail_status: String,
    pub favicon_url: Option<String>,
    pub tags: Vec<String>,
    pub created_at: Timestamp,
}

impl Bookmark {
    pub fn public(&self) -> PublicBookmark {
        let full = self.resource();

        PublicBookmark {
            url: full.url,
            title: full.title,
            description: full.description,
            thumbnail_url: full.thumbnail_url,
            thumbnail_status: full.thumbnail_status,
            favicon_url: full.favicon_url,
            tags: full.tags,
            created_at: full.created_at,
        }
    }

    /// Public gets a fresh share token, so a link from an earlier share stays dead. Private clears the
    /// token, and the screenshot gets a new file name, because the old name was on the share page...
    pub async fn set_public(&mut self, public: bool) -> laravel::Result<()> {
        if public == self.is_public && (!public || self.share_token.is_some()) {
            return Ok(());
        }

        let token = public.then(|| laravel::str::random(22));
        let mut thumbnail = self.thumbnail_path.clone();
        // Copy now, delete the old name after the commit: if the transaction rolls back, the row
        // still points at a file that exists...
        if !public && let Some(old) = self.thumbnail_path.clone() {
            let renamed = format!("thumbnails/{}.jpg", laravel::str::random(22));
            if storage::copy(&old, &renamed).await.is_ok() {
                thumbnail = Some(renamed);
                // A failed delete would fail the request after the commit; the rename already took effect.
                db::after_commit(async move || {
                    let _ = storage::delete(&old).await;
                    Ok(())
                })
                .await?;
            }
        }

        update!(self { is_public: public, share_token: token, thumbnail_path: thumbnail }).await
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
