package jobs

import (
	"context"
	"crypto/rand"
	"errors"
	"log/slog"
	"time"

	"go.laravel.com/db"
	"go.laravel.com/event"
	"go.laravel.com/model"
	"go.laravel.com/queue"
	"go.laravel.com/storage"

	"app/events"
	"app/models"
	"app/services"
	"app/support/screenshot"
)

// CaptureScreenshot screenshots a bookmark's page for its thumbnail. It carries the URL it was queued
// for: if the bookmark's URL changed since, a newer job owns the thumbnail and this one does nothing...
type CaptureScreenshot struct {
	BookmarkID int64
	URL        string
}

func (CaptureScreenshot) JobOptions() queue.Options {
	// A page that fails once will most likely fail again: the card has "다시 시도"...
	return queue.Options{Tries: 1, Timeout: time.Minute}
}

func (j CaptureScreenshot) Handle(ctx context.Context) error {
	if _, ok, err := j.current(ctx); !ok || err != nil {
		return err
	}

	jpeg, err := services.From(ctx).Screenshots.Capture(ctx, j.URL)
	if errors.Is(err, screenshot.ErrFailed) {
		slog.WarnContext(ctx, "screenshot failed", "bookmark", j.BookmarkID, "error", err)

		return j.markFailed(ctx)
	}
	if err != nil {
		return err
	}

	path := "thumbnails/" + rand.Text()[:22] + ".jpg"
	if err := storage.Put(ctx, path, jpeg); err != nil {
		return err
	}

	// Check again in the transaction: the URL may have changed while Chromium ran...
	var previous *string
	stale := false
	err = db.Transaction(ctx, func(ctx context.Context) error {
		bookmark, ok, err := j.current(ctx)
		if err != nil || !ok {
			stale = true

			return err
		}
		previous = bookmark.ThumbnailPath
		if err := model.Update(ctx, &bookmark, db.Values{"thumbnail_path": path, "thumbnail_status": "ready"}); err != nil {
			return err
		}

		// Queued once the transaction commits, so a tab that fetches the bookmark sees the screenshot.
		return event.Dispatch(ctx, processed(bookmark))
	})

	switch {
	case err != nil || stale:
		_ = storage.Delete(ctx, path)
	case previous != nil:
		_ = storage.Delete(ctx, *previous)
	}

	return err
}

func (j CaptureScreenshot) Failed(ctx context.Context, err error) error {
	return j.markFailed(ctx)
}

func (j CaptureScreenshot) current(ctx context.Context) (models.Bookmark, bool, error) {
	bookmark, err := model.Query[models.Bookmark]().Where("id", "=", j.BookmarkID).Where("url", "=", j.URL).First(ctx)
	if db.IsNotFound(err) {
		return bookmark, false, nil
	}

	return bookmark, err == nil, err
}

func (j CaptureScreenshot) markFailed(ctx context.Context) error {
	bookmark, ok, err := j.current(ctx)
	if err != nil || !ok {
		return err
	}
	previous := bookmark.ThumbnailPath

	if err := model.Update(ctx, &bookmark, db.Values{"thumbnail_path": nil, "thumbnail_status": "failed"}); err != nil {
		return err
	}
	if previous != nil {
		_ = storage.Delete(ctx, *previous)
	}

	return event.Dispatch(ctx, processed(bookmark))
}

// processed is the broadcast that tells the owner's tabs a worker is done with the bookmark.
func processed(bookmark models.Bookmark) events.BookmarkProcessed {
	return events.BookmarkProcessed{BookmarkID: bookmark.ID, UserID: bookmark.UserID}
}
