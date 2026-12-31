package listeners

import (
	"context"

	"go.laravel.com/queue"
	"go.laravel.com/storage"

	"app/actions"
	"app/events"
)

// QueueScreenshot marks the thumbnail pending and queues a screenshot of the new page.
func QueueScreenshot(ctx context.Context, e events.BookmarkPageChanged) error {
	return actions.QueueScreenshot(ctx, &e.Bookmark)
}

// QueueAnalysis queues a summary and tag suggestions. Past the owner's AI budget the bookmark is
// kept without an analysis (ai_status stays "none").
func QueueAnalysis(ctx context.Context, e events.BookmarkPageChanged) error {
	_, err := actions.QueueAnalysis(ctx, &e.Bookmark)

	return err
}

// DeleteThumbnail removes a deleted bookmark's screenshot file on a queue worker, so deleting a
// bookmark doesn't wait on the disk.
type DeleteThumbnail struct {
	Path string
}

func QueueThumbnailDeletion(e events.BookmarkDeleted) DeleteThumbnail {
	if e.ThumbnailPath == nil {
		return DeleteThumbnail{}
	}

	return DeleteThumbnail{Path: *e.ThumbnailPath}
}

// ShouldQueue skips bookmarks that never had a screenshot.
func (j DeleteThumbnail) ShouldQueue() bool {
	return j.Path != ""
}

func (DeleteThumbnail) JobOptions() queue.Options {
	return queue.Options{Tries: 3}
}

func (j DeleteThumbnail) Handle(ctx context.Context) error {
	return storage.Delete(ctx, j.Path)
}
