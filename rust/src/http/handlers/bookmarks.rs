use laravel::db;
use laravel::http::{Created, NoContent};
use laravel::model::{create, update};
use laravel::prelude::*;
use laravel::time::Timestamp;
use serde::Serialize;
use laravel::validation::{InvalidInput, Sometimes};

use crate::events::{self, BookmarkDeleted, BookmarkPageChanged, BookmarkSaved};
use crate::models::{Bookmark, BookmarkPolicy, BookmarkResource, Tag, User};
use crate::support::fetch::Fetcher;
use crate::support::page_meta;

const MAX_TAGS: usize = 10;

#[laravel::query]
pub struct Filters {
    #[default]
    #[validate(max_length(200))]
    q: String,
    #[default]
    #[validate(max_length(30))]
    tag: String,
    #[default]
    favorite: String,
    #[default = 24]
    #[validate(min_value(1), max_value(100))]
    limit: u32,
    /// A search's next page number. A plain list's paginator reads its cursor itself.
    #[default]
    cursor: String,
}

#[laravel::input(fills = Bookmark)]
#[validate(authenticated)]
pub struct NewBookmark {
    #[validate(
        required.message("URL을 입력해주세요"),
        max_length(2048).message("URL이 너무 깁니다"),
        url.message("http(s) URL을 입력해주세요"),
    )]
    url: String,
    // No title: the page is read for one. A description or favicon the user sent, even as null,
    // wins over the page's...
    #[fill(skip)]
    #[validate(max_length(500).message("제목은 500자 이하로 입력해주세요"))]
    title: Option<String>,
    #[fill(skip)]
    #[validate(max_length(500).message("설명은 500자 이하로 입력해주세요"))]
    description: Sometimes<Option<String>>,
    #[fill(skip)]
    #[serde(rename = "faviconUrl")]
    #[validate(
        max_length(2048).message("파비콘 URL이 올바르지 않습니다"),
        url.message("파비콘 URL이 올바르지 않습니다"),
    )]
    favicon_url: Sometimes<Option<String>>,
    // Blank items arrive as null (ConvertEmptyStringsToNull)...
    #[fill(skip)]
    #[serde(default)]
    #[validate(each(max_length(30).message("태그는 30자 이하로 입력해주세요")))]
    tags: Vec<Option<String>>,
    #[serde(rename = "isFavorite", default)]
    is_favorite: bool,
}

/// A field left out stays as it is; a nullable field sent as null is cleared...
#[laravel::input(fills = Bookmark)]
#[validate(authenticated)]
pub struct EditedBookmark {
    #[validate(
        required.message("URL을 입력해주세요"),
        max_length(2048).message("URL이 너무 깁니다"),
        url.message("http(s) URL을 입력해주세요"),
    )]
    url: Sometimes<String>,
    #[validate(
        required.message("제목을 입력해주세요"),
        max_length(500).message("제목은 500자 이하로 입력해주세요"),
    )]
    title: Sometimes<String>,
    #[validate(max_length(500).message("설명은 500자 이하로 입력해주세요"))]
    description: Sometimes<Option<String>>,
    #[serde(rename = "faviconUrl")]
    #[validate(
        max_length(2048).message("파비콘 URL이 올바르지 않습니다"),
        url.message("파비콘 URL이 올바르지 않습니다"),
    )]
    favicon_url: Sometimes<Option<String>>,
    #[fill(skip)]
    #[validate(each(max_length(30).message("태그는 30자 이하로 입력해주세요")))]
    tags: Sometimes<Vec<Option<String>>>,
    #[serde(rename = "isFavorite")]
    is_favorite: Sometimes<bool>,
    #[fill(skip)]
    #[serde(rename = "isPublic")]
    is_public: Sometimes<bool>,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct BookmarkList {
    items: Vec<BookmarkResource>,
    total: u64,
    next_cursor: Option<String>,
}

pub async fn index(
    Authenticated(user): Authenticated<User>,
    Query(filters): Query<Filters>,
) -> laravel::Result<Json<BookmarkList>> {
    let q = filters.q.trim();
    if !q.is_empty() {
        return searched(&user, q, &filters).await.map(Json);
    }

    let mut query = user.bookmarks();
    let tag = filters.tag.trim().to_lowercase();
    if !tag.is_empty() {
        query = query.has_where(Bookmark::tags, Tag::name.eq(tag));
    }
    if matches!(filters.favorite.as_str(), "1" | "true") {
        query = query.filter(Bookmark::is_favorite.eq(true));
    }

    let total = query.count().await?;
    // Newest first; the id breaks ties between bookmarks saved in the same instant. The paginator
    // reads the `cursor` query parameter itself...
    let page = query
        .with(Bookmark::tags)
        .order_by(Bookmark::created_at.desc())
        .order_by(Bookmark::id.desc())
        .cursor_paginate(u64::from(filters.limit))
        .await?;

    Ok(Json(BookmarkList {
        items: page.items().iter().map(Bookmark::resource).collect(),
        total,
        next_cursor: page.next_cursor(),
    }))
}

/// A search box query goes to the search engine, best match first. Its cursor is the next page
/// number: the engine ranks by relevance, so there is no date to continue from.
async fn searched(user: &User, q: &str, filters: &Filters) -> laravel::Result<BookmarkList> {
    let page = filters.cursor.parse::<u64>().unwrap_or(1).max(1);
    let mut search = Bookmark::search(q)
        .filter(Bookmark::user_id.eq(user.id))
        .when(matches!(filters.favorite.as_str(), "1" | "true"), |search| {
            search.filter(Bookmark::is_favorite.eq(true))
        });

    // The index holds no tags: the tag's bookmarks come from the database.
    let tag = filters.tag.trim().to_lowercase();
    if !tag.is_empty() {
        let ids = user.bookmarks().has_where(Bookmark::tags, Tag::name.eq(tag)).pluck(Bookmark::id).await?;
        search = search.filter(Bookmark::id.is_in(ids));
    }

    let results = search.with(Bookmark::tags).paginate(u64::from(filters.limit)).page(page).await?;
    let next_cursor = results.has_more_pages().then(|| (page + 1).to_string());

    Ok(BookmarkList {
        total: results.total(),
        items: results.into_items().iter().map(Bookmark::resource).collect(),
        next_cursor,
    })
}

pub async fn show(user: Authenticated<User>, bookmark: Bookmark) -> laravel::Result<Json<BookmarkResource>> {
    user.authorize(BookmarkPolicy::manage, &bookmark).await?;

    Ok(Json(resource(bookmark.id).await?))
}

pub async fn store(
    Authenticated(user): Authenticated<User>,
    fetcher: Inject<Fetcher>,
    Valid(input): Valid<NewBookmark>,
) -> laravel::Result<Created<BookmarkResource>> {
    let tags = checked_tags(&input.tags)?;
    let mut title = input.title.clone().unwrap_or_else(|| input.url.clone());
    let mut description = input.description.present().cloned().flatten();
    let mut favicon_url = input.favicon_url.present().cloned().flatten();

    if input.title.is_none()
        && let Ok(meta) = page_meta::read(&fetcher, &input.url).await
    {
        title = meta.title.unwrap_or(title);
        if input.description.is_missing() {
            description = meta.description;
        }
        if input.favicon_url.is_missing() {
            favicon_url = meta.favicon_url;
        }
    }

    let id = db::transaction(async |_tx| {
        let bookmark = create!(Bookmark {
            user: &user,
            title: &title,
            description: description.as_deref(),
            favicon_url: favicon_url.as_deref(),
            ..&input
        })
        .await?;
        sync_tags(&user, &bookmark, &tags).await?;
        let id = bookmark.id;
        BookmarkPageChanged { bookmark }.dispatch().await?;
        // to_others: the tab that sent the request already shows the change.
        events::broadcast(BookmarkSaved { bookmark_id: id, user_id: user.id }).to_others().await?;

        Ok(id)
    })
    .await?;

    Ok(Created(resource(id).await?))
}

pub async fn update(
    user: Authenticated<User>,
    mut bookmark: Bookmark,
    Valid(input): Valid<EditedBookmark>,
) -> laravel::Result<Json<BookmarkResource>> {
    user.authorize(BookmarkPolicy::manage, &bookmark).await?;
    let tags = match input.tags.present() {
        Some(names) => Some(checked_tags(names)?),
        None => None,
    };

    let old_url = bookmark.url.clone();

    db::transaction(async |_tx| {
        update!(bookmark { ..&input }).await?;
        if let Some(tags) = &tags {
            sync_tags(&user, &bookmark, tags).await?;
        }
        if let Some(public) = input.is_public.present() {
            bookmark.set_public(*public).await?;
        }
        // A new URL is a new page: the old screenshot, summary and suggestions are wrong now...
        if bookmark.url != old_url {
            update!(bookmark {
                summary: None::<String>,
                summarized_at: None::<Timestamp>,
                suggested_tags: None::<Vec<String>>,
                ai_status: "none",
            })
            .await?;
            BookmarkPageChanged { bookmark: bookmark.clone() }.dispatch().await?;
        }
        events::broadcast(BookmarkSaved { bookmark_id: bookmark.id, user_id: bookmark.user_id })
            .to_others()
            .await
    })
    .await?;

    Ok(Json(resource(bookmark.id).await?))
}

pub async fn destroy(user: Authenticated<User>, bookmark: Bookmark) -> laravel::Result<NoContent> {
    user.authorize(BookmarkPolicy::manage, &bookmark).await?;

    // `delete` consumes the model, so the event takes its values first.
    let deleted = BookmarkDeleted {
        bookmark_id: bookmark.id,
        user_id: bookmark.user_id,
        thumbnail_path: bookmark.thumbnail_path.clone(),
    };
    db::transaction(async |_tx| {
        bookmark.delete().await?;
        delete_unused_tags(&user).await?;
        // to_others: the tab that deleted it has already taken the card away.
        events::broadcast(deleted).to_others().await
    })
    .await?;

    Ok(NoContent)
}

pub(crate) async fn resource(id: u64) -> laravel::Result<BookmarkResource> {
    let bookmark = Bookmark::query().with(Bookmark::tags).find_or_fail(id).await?;

    Ok(bookmark.resource())
}

/// Trims, lowercases and dedupes, keeping the order given; blank items are already null...
fn checked_tags(names: &[Option<String>]) -> laravel::Result<Vec<String>> {
    let mut tags: Vec<String> = Vec::new();
    for name in names.iter().flatten() {
        let tag = name.trim().to_lowercase();
        if !tag.is_empty() && !tags.contains(&tag) {
            tags.push(tag);
        }
    }

    if tags.len() > MAX_TAGS {
        let mut errors = InvalidInput::new();
        errors.add("tags", "태그는 최대 10개까지 추가할 수 있습니다");
        return Err(errors.into());
    }

    Ok(tags)
}

async fn sync_tags(user: &User, bookmark: &Bookmark, names: &[String]) -> laravel::Result<()> {
    let mut ids = Vec::with_capacity(names.len());
    for name in names {
        let tag = Tag::first_or_create(Tag::user_id.eq(user.id) & Tag::name.eq(name), create!(Tag { .. })).await?;
        ids.push(tag.id);
    }

    bookmark.tags().sync(&ids).await?;

    delete_unused_tags(user).await
}

async fn delete_unused_tags(user: &User) -> laravel::Result<()> {
    user.tags().doesnt_have(Tag::bookmarks).delete().await?;

    Ok(())
}
