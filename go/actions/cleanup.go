package actions

import (
	"context"
	"time"

	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/storage"

	"app/models"
)

// FailStuckScreenshots: a screenshot job runs for a minute at most, so a bookmark still pending long
// after that lost its job (worker killed, queue cleared). Failed, the card offers "다시 시도"; if the
// lost job does run later, it still sets ready...
func FailStuckScreenshots(ctx context.Context, after time.Duration) (int64, error) {
	return model.Query[models.Bookmark]().
		Where("thumbnail_status", "=", "pending").
		Where("updated_at", "<", date.Now(ctx).Add(-after)).
		Update(ctx, db.Values{"thumbnail_status": "failed"})
}

// SweepThumbnails deletes screenshot files no bookmark points to. Files younger than an hour stay:
// a running job writes its file before it saves the path. File times come from the real clock, so the
// cutoff does too (time travel in tests moves date.Now, not the files)...
func SweepThumbnails(ctx context.Context) (int, error) {
	cutoff := time.Now().Add(-time.Hour)
	var old []string
	for path, err := range storage.Files(ctx, "thumbnails") {
		if err != nil {
			return 0, err
		}
		modified, err := storage.LastModified(ctx, path)
		if err != nil {
			return 0, err
		}
		if modified.Before(cutoff) {
			old = append(old, path)
		}
	}

	deleted := 0
	for chunk := range chunks(old, 500) {
		used, err := model.Query[models.Bookmark]().WhereIn("thumbnail_path", chunk).Pluck[string](ctx, "thumbnail_path")
		if err != nil {
			return deleted, err
		}
		for _, path := range chunk {
			if !contains(used, path) {
				if err := storage.Delete(ctx, path); err != nil {
					return deleted, err
				}
				deleted++
			}
		}
	}

	return deleted, nil
}

func chunks(items []string, size int) func(func([]string) bool) {
	return func(yield func([]string) bool) {
		for start := 0; start < len(items); start += size {
			if !yield(items[start:min(start+size, len(items))]) {
				return
			}
		}
	}
}

func contains(items []string, want string) bool {
	for _, item := range items {
		if item == want {
			return true
		}
	}

	return false
}
