use laravel::config::Section;
use laravel::db;
use laravel::model::update;
use laravel::prelude::*;
use laravel::queue::{Queueable, job};
use laravel::storage;

use crate::config::services::Markly;
use crate::events;
use crate::models::Bookmark;
use crate::support::fetch::Fetcher;
use crate::support::screenshot;

/// Screenshots a bookmark's page for its thumbnail. It carries the URL it was queued for: if the
/// bookmark's URL changed since, a newer job owns the thumbnail and this one does nothing...
#[derive(Queueable)]
pub struct CaptureScreenshot {
    pub bookmark_id: u64,
    pub url: String,
}

// A page that fails once will most likely fail again: the card has "다시 시도"...
#[job(tries = 1, timeout = 1.minutes())]
impl CaptureScreenshot {
    async fn handle(self, fetcher: Inject<Fetcher>, settings: Section<Markly>) -> laravel::Result<()> {
        if self.current().await?.is_none() {
            return Ok(());
        }

        let jpeg = match screenshot::capture(&fetcher.policy, &settings, &self.url).await {
            Ok(jpeg) => jpeg,
            Err(error) => {
                tracing::warn!(bookmark = self.bookmark_id, %error, "screenshot failed");
                return self.mark_failed().await;
            }
        };

        let path = format!("thumbnails/{}.jpg", laravel::str::random(22));
        storage::put(&path, jpeg).await?;

        // Check again in the transaction: the URL may have changed while Chromium ran...
        let previous = db::transaction(async |_tx| {
            let Some(mut bookmark) = self.current().await? else {
                return Ok(None);
            };
            let previous = bookmark.thumbnail_path.clone();
            update!(bookmark { thumbnail_path: &path, thumbnail_status: "ready" }).await?;
            // Queued once the transaction commits, so a tab that fetches the bookmark sees the screenshot.
            events::processed(&bookmark).await?;

            Ok(Some(previous))
        })
        .await;

        match &previous {
            Ok(Some(Some(old))) => storage::delete(old).await?,
            Ok(Some(None)) => {}
            Ok(None) | Err(_) => storage::delete(&path).await?,
        }

        previous.map(|_| ())
    }

    async fn failed(self, _error: &laravel::Error) -> laravel::Result<()> {
        self.mark_failed().await
    }
}

impl CaptureScreenshot {
    async fn current(&self) -> laravel::Result<Option<Bookmark>> {
        Bookmark::first_where(Bookmark::id.eq(self.bookmark_id) & Bookmark::url.eq(&self.url)).await
    }

    async fn mark_failed(&self) -> laravel::Result<()> {
        let Some(mut bookmark) = self.current().await? else {
            return Ok(());
        };
        let previous = bookmark.thumbnail_path.clone();

        update!(bookmark { thumbnail_path: None, thumbnail_status: "failed" }).await?;
        if let Some(old) = previous {
            storage::delete(&old).await?;
        }

        events::processed(&bookmark).await
    }
}
