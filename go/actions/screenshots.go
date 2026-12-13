package actions

import (
	"context"

	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/queue"

	"app/jobs"
	"app/models"
)

// QueueScreenshot marks the thumbnail pending and queues a screenshot of the bookmark's current URL.
// Inside a transaction, the job is pushed once the transaction commits...
func QueueScreenshot(ctx context.Context, bookmark *models.Bookmark) error {
	if err := model.Update(ctx, bookmark, db.Values{"thumbnail_status": "pending"}); err != nil {
		return err
	}

	_, err := queue.Dispatch(ctx, jobs.CaptureScreenshot{BookmarkID: bookmark.ID, URL: bookmark.URL})

	return err
}
