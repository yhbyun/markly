package feature_test

import (
	"os"
	"path/filepath"
	"testing"
	"time"

	"go.laravel.com/config"
	"go.laravel.com/laraveltest"
	"go.laravel.com/storage"

	"app/database/factories"
	"app/models"
	"app/tests"
)

func TestSweepDeletesOldFilesNoBookmarkUses(t *testing.T) {
	client := tests.New(t, laraveltest.FakeDisk())
	for _, name := range []string{"used", "orphan"} {
		_ = storage.Put(client.Context(), "thumbnails/"+name+".jpg", []byte("x"))
	}
	_ = storage.Put(client.Context(), "thumbnails/fresh.jpg", []byte("x")) // a job may be saving it...
	client.Create(factories.Bookmark, func(b *models.Bookmark) { b.ThumbnailPath = new("thumbnails/used.jpg") })

	// File times come from the real clock, so age the files themselves rather than travel...
	root := config.From(client.Context()).Filesystems.Disks["local"].(config.LocalDisk).Root
	dayAgo := time.Now().Add(-24 * time.Hour)
	for _, name := range []string{"used", "orphan"} {
		if err := os.Chtimes(filepath.Join(root, "thumbnails", name+".jpg"), dayAgo, dayAgo); err != nil {
			t.Fatal(err)
		}
	}

	client.Command("markly:sweep-thumbnails").AssertSuccessful().AssertOutputContains("Deleted 1")

	client.Disk("local").
		AssertExists("thumbnails/used.jpg").
		AssertExists("thumbnails/fresh.jpg").
		AssertMissing("thumbnails/orphan.jpg")
}

func TestLongPendingScreenshotsAreMarkedFailed(t *testing.T) {
	client := tests.New(t)
	stuck := client.Create(factories.Bookmark, func(b *models.Bookmark) { b.ThumbnailStatus = "pending" })
	client.Travel(time.Hour)
	running := client.Create(factories.Bookmark, func(b *models.Bookmark) { b.ThumbnailStatus = "pending" })

	client.Command("markly:fail-stuck-screenshots").AssertSuccessful()

	client.AssertDatabaseHas("bookmarks", map[string]any{"id": stuck.ID, "thumbnail_status": "failed"})
	client.AssertDatabaseHas("bookmarks", map[string]any{"id": running.ID, "thumbnail_status": "pending"})
}

func TestTheCleanupsAreScheduled(t *testing.T) {
	client := tests.New(t)

	client.Command("schedule:list").
		AssertSuccessful().
		AssertOutputContains("markly:fail-stuck-screenshots").
		AssertOutputContains("markly:sweep-thumbnails").
		AssertOutputContains("queue:flush --hours=168")
}
