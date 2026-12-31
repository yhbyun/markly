package feature_test

import (
	"context"
	"errors"
	"fmt"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/event"
	"go.laravel.com/eventtest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/queuetest"
	"go.laravel.com/storage"

	"app/database/factories"
	"app/events"
	"app/jobs"
	"app/listeners"
	"app/models"
	"app/tests"
)

// Which requests dispatch which event

func TestSavingABookmarkDispatchesBookmarkPageChanged(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	dispatched := eventtest.New(client, eventtest.Only(events.BookmarkPageChanged{}))

	created := client.ActingAs(&user).
		PostJSON("/api/bookmarks", map[string]any{"url": "https://example.com", "title": "Example"}).
		AssertCreated().
		JSON[struct {
		ID int64 `json:"id"`
	}]()

	dispatched.AssertDispatchedTimes[events.BookmarkPageChanged](1)
	dispatched.AssertDispatched(func(e events.BookmarkPageChanged) bool { return e.Bookmark.ID == created.ID })
}

func TestANewURLDispatchesItAgainOtherEditsDoNot(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) { b.URL = "https://example.com/a" })
	dispatched := eventtest.New(client, eventtest.Only(events.BookmarkPageChanged{}))
	path := fmt.Sprintf("/api/bookmarks/%d", bookmark.ID)

	client.ActingAs(&user).PatchJSON(path, map[string]any{"title": "Renamed"}).AssertOK()
	dispatched.AssertNotDispatched[events.BookmarkPageChanged]()

	client.ActingAs(&user).PatchJSON(path, map[string]any{"url": "https://example.com/b"}).AssertOK()
	dispatched.AssertDispatchedTimes[events.BookmarkPageChanged](1)
}

func TestTheEventWaitsForTheTransactionAndARollbackDropsIt(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	bookmark := client.Create(factories.Bookmark.For(user))
	dispatched := eventtest.New(client, eventtest.Only(events.BookmarkPageChanged{}))
	ctx := client.Context()

	err := db.Transaction(ctx, func(ctx context.Context) error {
		if err := event.Dispatch(ctx, events.BookmarkPageChanged{Bookmark: bookmark}); err != nil {
			return err
		}
		dispatched.AssertNotDispatched[events.BookmarkPageChanged]()

		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
	dispatched.AssertDispatchedTimes[events.BookmarkPageChanged](1)

	_ = db.Transaction(ctx, func(ctx context.Context) error {
		_ = event.Dispatch(ctx, events.BookmarkPageChanged{Bookmark: bookmark})

		return errors.New("roll back")
	})
	dispatched.AssertDispatchedTimes[events.BookmarkPageChanged](1)
}

func TestDeletingABookmarkDispatchesBookmarkDeletedWithItsImagePath(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) {
		b.ThumbnailPath = new("thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg")
	})
	dispatched := eventtest.New(client, eventtest.Only(events.BookmarkDeleted{}))

	client.ActingAs(&user).DeleteJSON(fmt.Sprintf("/api/bookmarks/%d", bookmark.ID)).AssertNoContent()

	dispatched.AssertDispatched(func(e events.BookmarkDeleted) bool {
		return e.BookmarkID == bookmark.ID && e.ThumbnailPath != nil && *e.ThumbnailPath == "thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg"
	})
}

// The listeners

func TestThePageListenersQueueAScreenshotAndAnAnalysis(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	bookmark := client.Create(factories.Bookmark.For(user))
	queued := queuetest.New(client)
	e := events.BookmarkPageChanged{Bookmark: bookmark}

	if err := listeners.QueueScreenshot(client.Context(), e); err != nil {
		t.Fatal(err)
	}
	if err := listeners.QueueAnalysis(client.Context(), e); err != nil {
		t.Fatal(err)
	}

	queued.AssertPushed[jobs.CaptureScreenshot]()
	queued.AssertPushed[jobs.AnalyzeBookmark]()
	fresh, err := model.Find[models.Bookmark](client.Context(), bookmark.ID)
	if err != nil {
		t.Fatal(err)
	}
	if fresh.ThumbnailStatus != "pending" || fresh.AIStatus != "pending" {
		t.Fatalf("statuses = %q, %q, want pending, pending", fresh.ThumbnailStatus, fresh.AIStatus)
	}
}

func TestDeletingABookmarkQueuesTheImageRemoval(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) {
		b.ThumbnailPath = new("thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg")
	})
	queued := queuetest.New(client)

	client.ActingAs(&user).DeleteJSON(fmt.Sprintf("/api/bookmarks/%d", bookmark.ID)).AssertNoContent()

	queued.AssertPushed(func(job queuetest.Job[listeners.DeleteThumbnail]) bool {
		return job.Job.Path == "thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg"
	})
}

func TestABookmarkWithoutAnImageQueuesNothing(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) { b.ThumbnailPath = nil })
	queued := queuetest.New(client)

	client.ActingAs(&user).DeleteJSON(fmt.Sprintf("/api/bookmarks/%d", bookmark.ID)).AssertNoContent()

	queued.AssertNotPushed[listeners.DeleteThumbnail]()
}

func TestTheQueuedListenerDeletesTheImage(t *testing.T) {
	client := tests.New(t, laraveltest.FakeDisk())
	_ = storage.Put(client.Context(), "thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg", []byte(fakeJPEG))

	job := listeners.QueueThumbnailDeletion(events.BookmarkDeleted{BookmarkID: 1, ThumbnailPath: new("thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg")})
	client.Attempt(job).AssertSucceeded()

	client.Disk("local").AssertMissing("thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg")
}
