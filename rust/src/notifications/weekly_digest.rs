use laravel::mail::Mailable;
use laravel::notification;
use laravel::prelude::*;
use laravel::slack::{self, Button, Message, Section};
use laravel::url;
use serde::Serialize;

use crate::http::handlers::digests;
use crate::models::{Bookmark, User};

/// The mail lists this many bookmarks and counts the rest.
pub const DIGEST_SHOWN: u64 = 10;

/// The bookmarks a user saved in the last week, by mail, and to Slack when the user saved a
/// webhook. Channel methods are synchronous and run where the notification is queued, so the
/// command loads the bookmarks and hands them over.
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

    /// Skipped for a user without a webhook: `slack_route` returns `None`.
    fn slack(&self, _user: &User) -> laravel::Result<Message> {
        let subject = subject(self.total);
        let mut message = Message::new(&subject).header(&subject);
        for bookmark in &self.bookmarks {
            // Strings are escaped wherever they go in a message; markdown! escapes its arguments
            // too, except the Markdown that slack::link returns.
            let link = slack::link(&bookmark.url, bookmark.title.limit(150));
            let text = match &bookmark.summary {
                Some(summary) => slack::markdown!("*{}*\n{}", link, summary.limit(140)),
                None => slack::markdown!("*{}*", link),
            };
            message = message.section(Section::new(text));
        }
        let more = self.total.saturating_sub(self.bookmarks.len() as u64);
        if more > 0 {
            message = message.context([format!("외 {more}개는 Markly에서 볼 수 있어요.")]);
        }

        Ok(message.actions([Button::link("Markly 열기", url::to("/")).primary()]))
    }
}

fn subject(total: u64) -> String {
    format!("이번 주에 저장한 북마크 {total}개")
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
        subject(self.total)
    }
}

/// A link that works without signing in, for as long as APP_KEY stays the same.
pub fn unsubscribe_url(user: &User) -> laravel::Result<String> {
    url::signed_route(digests::show, user.id)
}
