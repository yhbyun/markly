package actions

import (
	"context"

	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/queue"

	"app/jobs"
	"app/models"
	"app/support/aibudget"
)

// QueueAnalysis marks the AI results pending and queues a summary and tag suggestions for the
// bookmark's current URL. The old results stay visible until the new ones arrive. Inside a
// transaction, the job is pushed once the transaction commits. It reports false, and queues
// nothing, when the owner has used up their AI budget.
func QueueAnalysis(ctx context.Context, bookmark *models.Bookmark) (bool, error) {
	if over, err := aibudget.Exceeded(ctx, bookmark.UserID); over || err != nil {
		return false, err
	}
	if err := model.Update(ctx, bookmark, db.Values{"ai_status": "pending"}); err != nil {
		return false, err
	}

	_, err := queue.Dispatch(ctx, jobs.AnalyzeBookmark{BookmarkID: bookmark.ID, URL: bookmark.URL})

	return err == nil, err
}
