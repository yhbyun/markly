package jobs

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"log/slog"
	"strconv"
	"strings"
	"time"

	"go.laravel.com/db"
	"go.laravel.com/event"
	"go.laravel.com/model"
	"go.laravel.com/queue"

	"app/agents"
	"app/models"
	"app/services"
	"app/support/aibudget"
	"app/support/pagetext"
	"app/support/suggestedtags"
)

// existingTagsInPrompt is how many of the user's most used tags go into the tag prompt.
const existingTagsInPrompt = 50

// AnalyzeBookmark reads a bookmark's page once and asks the models for a summary and for tag
// suggestions. It carries the URL it was queued for: if the bookmark's URL changed since, a newer
// job owns the results and this one does nothing.
//
// Unique per bookmark and URL: pressing "analyze" twice, or the listener and the button together,
// queue one job, not two rounds of paid model calls. The lock is a cache lock, held until the job
// finishes or fails for good, so a job for a new URL still gets through.
type AnalyzeBookmark struct {
	BookmarkID int64
	URL        string
}

func (AnalyzeBookmark) JobOptions() queue.Options {
	// A model call can fail for a moment (rate limit, overload): try again later.
	// UniqueFor: the lock expires on its own, in case a worker dies holding it. Longer than three
	// tries and their backoff.
	return queue.Options{
		Tries: 3, Backoff: []time.Duration{10 * time.Second, 30 * time.Second}, Timeout: 90 * time.Second,
		UniqueFor: 10 * time.Minute,
	}
}

func (j AnalyzeBookmark) UniqueID() string {
	sum := sha256.Sum256([]byte(j.URL))
	return strconv.FormatInt(j.BookmarkID, 10) + ":" + hex.EncodeToString(sum[:])
}

func (j AnalyzeBookmark) Handle(ctx context.Context) error {
	bookmark, ok, err := j.current(ctx)
	if !ok || err != nil {
		return err
	}

	// Checked again here: jobs queued before the user ran out would otherwise all run.
	if over, err := aibudget.Exceeded(ctx, bookmark.UserID); over || err != nil {
		if err != nil {
			return err
		}
		slog.InfoContext(ctx, "analysis skipped: AI budget used up", "bookmark", j.BookmarkID)
		return j.markFailed(ctx)
	}

	// A page that can't be read now won't be readable on the next try either.
	text, err := pagetext.Read(ctx, services.From(ctx).Fetcher, j.URL)
	if err != nil {
		slog.WarnContext(ctx, "analysis failed: page not read", "bookmark", j.BookmarkID, "error", err)
		return j.markFailed(ctx)
	}
	if text == "" {
		return j.markFailed(ctx)
	}

	existing, err := model.Query[models.Tag]().
		Where("user_id", "=", bookmark.UserID).
		WithCount("bookmarks").
		OrderByCountDesc("bookmarks").
		OrderBy("name").
		Limit(existingTagsInPrompt).
		Pluck[string](ctx, "name")
	if err != nil {
		return err
	}
	withTags, err := model.Query[models.Bookmark]().With("tags").Find(ctx, bookmark.ID)
	if err != nil {
		return err
	}
	current := make([]string, 0, len(withTags.Tags))
	for _, tag := range withTags.Tags {
		current = append(current, tag.Name)
	}

	// Model errors are returned: the queue tries again after the backoff, and Failed runs after the last try.
	// Each run is recorded as soon as it returns, so a retry after the second call fails still
	// counts the first one.
	summary, err := agents.BookmarkSummarizer.Prompt(agents.SummaryPrompt(bookmark.Title, text)).Run(ctx)
	if err != nil {
		return err
	}
	if err := aibudget.Record(ctx, bookmark.UserID, "summary", summary.Usage, summary.Model); err != nil {
		return err
	}
	reply, err := agents.TagSuggester.Prompt(agents.TagPrompt(bookmark.Title, text, existing, current)).Run(ctx)
	if err != nil {
		return err
	}
	if err := aibudget.Record(ctx, bookmark.UserID, "tags", reply.Usage, reply.Model); err != nil {
		return err
	}
	suggested := suggestedtags.Clean(reply.Output.Tags, current)

	// Check again in the transaction: the URL may have changed while the models ran.
	return db.Transaction(ctx, func(ctx context.Context) error {
		bookmark, ok, err := j.current(ctx)
		if !ok || err != nil {
			return err
		}

		if err := model.Update(ctx, &bookmark, db.Values{
			"summary":        strings.TrimSpace(summary.Text),
			"summarized_at":  time.Now(),
			"suggested_tags": &suggested,
			"ai_status":      "ready",
		}); err != nil {
			return err
		}

		return event.Dispatch(ctx, processed(bookmark))
	})
}

func (j AnalyzeBookmark) Failed(ctx context.Context, err error) error {
	return j.markFailed(ctx)
}

func (j AnalyzeBookmark) current(ctx context.Context) (models.Bookmark, bool, error) {
	bookmark, err := model.Query[models.Bookmark]().Where("id", "=", j.BookmarkID).Where("url", "=", j.URL).First(ctx)
	if db.IsNotFound(err) {
		return bookmark, false, nil
	}

	return bookmark, err == nil, err
}

func (j AnalyzeBookmark) markFailed(ctx context.Context) error {
	bookmark, ok, err := j.current(ctx)
	if !ok || err != nil {
		return err
	}

	if err := model.Update(ctx, &bookmark, db.Values{"ai_status": "failed"}); err != nil {
		return err
	}

	return event.Dispatch(ctx, processed(bookmark))
}
