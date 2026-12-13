package feature_test

import (
	"fmt"
	"os"
	"strings"
	"testing"

	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/process"
	"go.laravel.com/processtest"
	"go.laravel.com/queuetest"
	"go.laravel.com/storage"

	"app/database/factories"
	"app/jobs"
	"app/models"
	"app/tests"
)

const fakeJPEG = "\xFF\xD8\xFF\xE0fake-jpeg"

// fakeBrowser answers every Chromium run by writing a JPEG where its --screenshot flag points.
// The egress proxy is real: it runs in the job's own process...
func fakeBrowser(client *laraveltest.Client) *processtest.Fake {
	servicesOf(client).Screenshots.ChromiumPath = os.Args[0] // any executable: the fake answers first...

	return processtest.New(client).Respond("*", processtest.AnswerFunc(func(cmd *process.Command) processtest.Answer {
		for _, arg := range cmd.Args {
			if path, ok := strings.CutPrefix(arg, "--screenshot="); ok {
				_ = os.WriteFile(path, []byte(fakeJPEG), 0o644)
			}
		}

		return processtest.Result{}
	}))
}

func TestANewBookmarkQueuesAScreenshotOfItsURL(t *testing.T) {
	client, _ := actingUser(t)
	queued := queuetest.New(client)

	client.PostJSON("/api/bookmarks", map[string]any{"url": "https://example.com/a", "title": "A"}).
		AssertJSONPath("thumbnailStatus", "pending")

	queued.AssertPushed(func(job queuetest.Job[jobs.CaptureScreenshot]) bool {
		return job.Job.URL == "https://example.com/a"
	})
}

func TestOnlyAChangedURLQueuesANewScreenshot(t *testing.T) {
	client, user := actingUser(t)
	queued := queuetest.New(client)
	bookmark := client.Create(factories.Bookmark.For("user", user), func(b *models.Bookmark) { b.URL = "https://example.com/a" })
	path := fmt.Sprintf("/api/bookmarks/%d", bookmark.ID)

	client.PatchJSON(path, map[string]any{"title": "Renamed"}).AssertOK()
	queued.AssertNothingPushed()

	client.PatchJSON(path, map[string]any{"url": "https://example.com/b"}).AssertJSONPath("thumbnailStatus", "pending")
	queued.AssertPushed(func(job queuetest.Job[jobs.CaptureScreenshot]) bool {
		return job.Job.URL == "https://example.com/b"
	})
}

func TestRetryQueuesAgain(t *testing.T) {
	client, user := actingUser(t)
	queued := queuetest.New(client)
	bookmark := client.Create(factories.Bookmark.For("user", user), func(b *models.Bookmark) { b.ThumbnailStatus = "failed" })

	client.PostJSON(fmt.Sprintf("/api/bookmarks/%d/screenshot", bookmark.ID), nil).AssertJSONPath("thumbnailStatus", "pending")
	queued.AssertPushedTimes[jobs.CaptureScreenshot](1)
}

func TestTheJobStoresTheImageAndReplacesTheOldOne(t *testing.T) {
	client := tests.New(t, laraveltest.FakeDisk())
	user := client.Create(factories.User)
	if err := storage.Put(client.Context(), "thumbnails/old.jpg", []byte("old")); err != nil {
		t.Fatal(err)
	}
	bookmark := client.Create(factories.Bookmark.For("user", user), func(b *models.Bookmark) {
		b.URL = "https://example.com/page"
		b.ThumbnailPath = new("thumbnails/old.jpg")
	})
	processes := fakeBrowser(client)

	client.Attempt(jobs.CaptureScreenshot{BookmarkID: bookmark.ID, URL: bookmark.URL}).AssertSucceeded()

	fresh, err := model.Find[models.Bookmark](client.Context(), bookmark.ID)
	if err != nil {
		t.Fatal(err)
	}
	if fresh.ThumbnailStatus != "ready" || fresh.ThumbnailPath == nil {
		t.Fatalf("bookmark = %+v", fresh)
	}
	client.Disk("local").AssertExists(*fresh.ThumbnailPath).AssertMissing("thumbnails/old.jpg")
	processes.AssertRanWhere(func(cmd *process.Command) bool {
		return strings.Join(cmd.Args, " ") != "" &&
			contains(cmd.Args, "--proxy-bypass-list=<-loopback>") &&
			contains(cmd.Args, "--disable-quic") &&
			cmd.Args[len(cmd.Args)-1] == "https://example.com/page"
	})

	client.ActingAs(&user).Get("/"+*fresh.ThumbnailPath).
		AssertOK().
		AssertHeader("Content-Type", "image/jpeg").
		AssertHeader("X-Content-Type-Options", "nosniff")
}

func TestAJobForAnOldURLDoesNothing(t *testing.T) {
	client := tests.New(t)
	bookmark := client.Create(factories.Bookmark, func(b *models.Bookmark) {
		b.URL = "https://example.com/new"
		b.ThumbnailStatus = "pending"
	})
	processes := fakeBrowser(client)

	client.Attempt(jobs.CaptureScreenshot{BookmarkID: bookmark.ID, URL: "https://example.com/old"}).AssertSucceeded()

	processes.AssertNothingRan()
	client.AssertDatabaseHas("bookmarks", map[string]any{"id": bookmark.ID, "thumbnail_status": "pending"})
}

func TestAnInternalURLFailsWithoutStartingABrowser(t *testing.T) {
	client := tests.New(t)
	bookmark := client.Create(factories.Bookmark, func(b *models.Bookmark) { b.URL = "http://169.254.169.254/" })
	processes := fakeBrowser(client)

	client.Attempt(jobs.CaptureScreenshot{BookmarkID: bookmark.ID, URL: bookmark.URL}).AssertSucceeded()

	processes.AssertNothingRan()
	client.AssertDatabaseHas("bookmarks", map[string]any{"id": bookmark.ID, "thumbnail_status": "failed"})
}

func TestDeletingABookmarkDeletesItsImage(t *testing.T) {
	client := tests.New(t, laraveltest.FakeDisk())
	user := client.Create(factories.User)
	_ = storage.Put(client.Context(), "thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg", []byte(fakeJPEG))
	bookmark := client.Create(factories.Bookmark.For("user", user), func(b *models.Bookmark) {
		b.ThumbnailPath = new("thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg")
	})

	client.ActingAs(&user).DeleteJSON(fmt.Sprintf("/api/bookmarks/%d", bookmark.ID)).AssertNoContent()

	client.Disk("local").AssertMissing("thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg")
}

func TestOnlyScreenshotNamesAreServed(t *testing.T) {
	client := tests.New(t)

	client.Get("/thumbnails/missing0000000000000000.jpg").AssertNotFound()
	client.Get("/thumbnails/..%2F.env").AssertNotFound()
}

func contains(args []string, want string) bool {
	for _, arg := range args {
		if arg == want {
			return true
		}
	}

	return false
}
