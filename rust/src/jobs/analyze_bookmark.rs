use laravel::ai::Agent;
use laravel::db;
use laravel::model::update;
use laravel::prelude::*;
use laravel::queue::{Queueable, job};
use sha2::{Digest, Sha256};

use crate::ai::{BookmarkSummarizer, TagSuggester};
use crate::events;
use crate::models::{Bookmark, Tag};
use crate::support::fetch::Fetcher;
use crate::support::{ai_budget, page_text, suggested_tags};

/// How many of the user's most used tags go into the tag prompt.
const EXISTING_TAGS_IN_PROMPT: u64 = 50;

/// Reads a bookmark's page once and asks the models for a summary and for tag suggestions. It
/// carries the URL it was queued for: if the bookmark's URL changed since, a newer job owns the
/// results and this one does nothing.
#[derive(Queueable)]
pub struct AnalyzeBookmark {
    pub bookmark_id: u64,
    pub url: String,
}

// A model call can fail for a moment (rate limit, overload): try again later.
/// Unique per bookmark and URL: pressing "analyze" twice, or the listener and the button together,
/// queue one job, not two rounds of paid model calls. The lock is a cache lock, held until the job
/// finishes or fails for good (or 10 minutes pass, in case a worker dies holding it), so a job for
/// a new URL still gets through.
#[job(tries = 3, backoff = [10.seconds(), 30.seconds()], timeout = 90.seconds(), unique_for = 10.minutes())]
impl AnalyzeBookmark {
    fn unique_id(&self) -> String {
        let hash: String = Sha256::digest(self.url.as_bytes()).iter().map(|b| format!("{b:02x}")).collect();
        format!("{}:{hash}", self.bookmark_id)
    }

    async fn handle(self, fetcher: Inject<Fetcher>) -> laravel::Result<()> {
        let Some(bookmark) = self.current().await? else {
            return Ok(());
        };

        // Checked again here: jobs queued before the user ran out would otherwise all run.
        if ai_budget::exceeded(bookmark.user_id).await? {
            tracing::info!(bookmark = self.bookmark_id, "analysis skipped: AI budget used up");
            return self.mark_failed().await;
        }

        // A page that can't be read now won't be readable on the next try either.
        let text = match page_text::read(&fetcher, &self.url).await {
            Ok(text) if !text.is_empty() => text,
            Ok(_) => return self.mark_failed().await,
            Err(error) => {
                tracing::warn!(bookmark = self.bookmark_id, %error, "analysis failed: page not read");
                return self.mark_failed().await;
            }
        };

        let existing: Vec<String> = Tag::query()
            .filter(Tag::user_id.eq(bookmark.user_id))
            .with_count(Tag::bookmarks)
            .order_by(Tag::bookmarks.count().desc())
            .order_by(Tag::name)
            .limit(EXISTING_TAGS_IN_PROMPT)
            .pluck(Tag::name)
            .await?;
        let current: Vec<String> = bookmark.tags().pluck(Tag::name).await?;

        // Model errors are returned: the queue tries again after the backoff, and `failed` runs
        // after the last try.
        // Each run is recorded as soon as it returns, so a retry after the second call fails still
        // counts the first one.
        let summary = BookmarkSummarizer.prompt(BookmarkSummarizer::prompt_for(&bookmark.title, &text)).await?;
        ai_budget::record(bookmark.user_id, "summary", &summary.usage, &summary.model).await?;
        let reply = TagSuggester
            .prompt(TagSuggester::prompt_for(&bookmark.title, &text, &existing, &current))
            .await?;
        ai_budget::record(bookmark.user_id, "tags", &reply.usage, &reply.model).await?;
        let suggested = suggested_tags::clean(reply.output.tags, &current);

        // Check again in the transaction: the URL may have changed while the models ran.
        db::transaction(async |_tx| {
            if let Some(mut bookmark) = self.current().await? {
                update!(bookmark {
                    summary: Some(summary.output.trim().to_owned()),
                    summarized_at: Some(laravel::now()),
                    suggested_tags: Some(&suggested),
                    ai_status: "ready",
                })
                .await?;
                // Queued once the transaction commits, so a tab that fetches the bookmark sees the summary.
                events::processed(&bookmark).await?;
            }
            Ok(())
        })
        .await
    }

    async fn failed(self, _error: &laravel::Error) -> laravel::Result<()> {
        self.mark_failed().await
    }
}

impl AnalyzeBookmark {
    async fn current(&self) -> laravel::Result<Option<Bookmark>> {
        Bookmark::first_where(Bookmark::id.eq(self.bookmark_id) & Bookmark::url.eq(&self.url)).await
    }

    async fn mark_failed(&self) -> laravel::Result<()> {
        if let Some(mut bookmark) = self.current().await? {
            update!(bookmark { ai_status: "failed" }).await?;
            events::processed(&bookmark).await?;
        }
        Ok(())
    }
}
