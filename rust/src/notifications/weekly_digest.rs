use laravel::mail::Mailable;
use laravel::notification;
use laravel::prelude::*;
use laravel::url;
use serde::Serialize;

use crate::http::handlers::digests;
use crate::models::{Bookmark, User};

/// The mail lists this many bookmarks and counts the rest.
pub const DIGEST_SHOWN: u64 = 10;

/// The bookmarks a user saved in the last week, by mail. Channel methods are synchronous and run
/// where the notification is queued, so the command loads the bookmarks and hands them over.
pub struct WeeklyDigest {
    /// The newest ones, at most [`DIGEST_SHOWN`].
    pub bookmarks: Vec<Bookmark>,
    /// Every bookmark saved in the week.
    pub total: u64,
}

#[notification]
impl WeeklyDigest {
    fn mail(&self, user: &User) -> laravel::Result<impl Mailable> {
        Ok(WeeklyDigestMail {
            bookmarks: self
                .bookmarks
                .iter()
                .map(|b| DigestItem { title: b.title.clone(), url: b.url.clone(), summary: b.summary.as_deref().map(|s| s.limit(140)) })
                .collect(),
            total: self.total,
            more: self.total.saturating_sub(self.bookmarks.len() as u64),
            unsubscribe: unsubscribe_url(user)?,
        })
    }
}

#[derive(Serialize)]
pub struct DigestItem {
    pub title: String,
    pub url: String,
    pub summary: Option<String>,
}

#[derive(Mailable)]
#[mail(subject = Self::subject, view = "mail.weekly-digest")]
pub struct WeeklyDigestMail {
    pub bookmarks: Vec<DigestItem>,
    pub total: u64,
    pub more: u64,
    pub unsubscribe: String,
}

impl WeeklyDigestMail {
    fn subject(&self) -> String {
        format!("이번 주에 저장한 북마크 {}개", self.total)
    }
}

/// A link that works without signing in, for as long as APP_KEY stays the same.
pub fn unsubscribe_url(user: &User) -> laravel::Result<String> {
    url::signed_route(digests::show, user.id)
}
