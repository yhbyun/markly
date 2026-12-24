package feature_test

import (
	"context"
	"errors"
	"fmt"
	"regexp"
	"strings"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/storage"

	"app/actions"
	"app/database/factories"
	"app/models"
	"app/tests"
)

func publish(t *testing.T, client *laraveltest.Client, bookmark models.Bookmark, public bool) string {
	t.Helper()
	body := client.PatchJSON(fmt.Sprintf("/api/bookmarks/%d", bookmark.ID), map[string]any{"isPublic": public}).
		AssertOK().JSON[struct {
		ShareURL *string `json:"shareUrl"`
	}]()
	if body.ShareURL == nil {
		return ""
	}

	return *body.ShareURL
}

func TestAPublicBookmarkIsVisibleToAnyoneWithTheLink(t *testing.T) {
	client := tests.New(t)
	owner := client.Create(factories.User, func(u *models.User) { u.Name = new("공유자") })
	bookmark := client.Create(factories.Bookmark.For(owner), func(b *models.Bookmark) { b.Title = "공개 글" })

	shareURL := publish(t, client.ActingAs(&owner), bookmark, true)
	if !regexp.MustCompile(`^/s/[A-Za-z0-9]{22}$`).MatchString(shareURL) {
		t.Fatalf("share url %q", shareURL)
	}

	client.Get(shareURL).
		AssertOK().
		AssertInertia("SharedBookmark").
		AssertProp("bookmark.title", "공개 글").
		AssertProp("owner.name", "공유자").
		AssertPropMissing("bookmark.id").
		AssertPropMissing("bookmark.shareUrl").
		AssertPropMissing("bookmark.isFavorite")
}

func TestMakingItPrivateKillsTheLinkAndTheScreenshotURL(t *testing.T) {
	client := tests.New(t, laraveltest.FakeDisk())
	owner := client.Create(factories.User)
	_ = storage.Put(client.Context(), "thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg", []byte(fakeJPEG))
	bookmark := client.Create(factories.Bookmark.For(owner), func(b *models.Bookmark) {
		b.ThumbnailPath = new("thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg")
	})
	acting := client.ActingAs(&owner)
	shareURL := publish(t, acting, bookmark, true)

	if publish(t, acting, bookmark, false) != "" {
		t.Fatal("a private bookmark still has a share url")
	}

	client.Get(shareURL).AssertNotFound().AssertInertia("Error").AssertProp("error.status", 404)
	client.Get("/thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg").AssertNotFound()
	fresh, _ := model.Find[models.Bookmark](client.Context(), bookmark.ID)
	if fresh.ThumbnailPath == nil || strings.Contains(*fresh.ThumbnailPath, "AAAA") {
		t.Fatalf("thumbnail path = %v", fresh.ThumbnailPath)
	}
	client.Disk("local").AssertExists(*fresh.ThumbnailPath)
}

func TestSharingAgainGivesANewLinkAndSavingAgainKeepsIt(t *testing.T) {
	client := tests.New(t)
	owner := client.Create(factories.User)
	bookmark := client.Create(factories.Bookmark.For(owner))
	acting := client.ActingAs(&owner)

	first := publish(t, acting, bookmark, true)
	if again := publish(t, acting, bookmark, true); again != first {
		t.Fatalf("publishing twice changed the link: %s -> %s", first, again)
	}
	publish(t, acting, bookmark, false)
	second := publish(t, acting, bookmark, true)

	if second == first {
		t.Fatal("re-sharing kept the old link")
	}
	client.Get(first).AssertNotFound()
	client.Get(second).AssertOK()
}

func TestNewBookmarksArePrivate(t *testing.T) {
	client, _ := actingUser(t)

	client.PostJSON("/api/bookmarks", map[string]any{"url": "https://example.com", "title": "x", "isPublic": true}).
		AssertJSON(map[string]any{"isPublic": false, "shareUrl": nil})
}

func TestUnknownTokensGetTheErrorPage(t *testing.T) {
	client := tests.New(t)
	client.Get("/s/" + strings.Repeat("a", 22)).AssertNotFound().AssertInertia("Error")
	// A mistyped link too: a route constraint would answer 404 before the Inertia middleware runs.
	client.Get("/s/short").AssertNotFound().AssertInertia("Error")
}

func TestARolledBackChangeKeepsTheScreenshotTheRowPointsAt(t *testing.T) {
	client := tests.New(t, laraveltest.FakeDisk())
	ctx := client.Context()
	_ = storage.Put(ctx, "thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg", []byte(fakeJPEG))
	bookmark := client.Create(factories.Bookmark, func(b *models.Bookmark) {
		b.ThumbnailPath = new("thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg")
	})
	if err := actions.SetPublic(ctx, &bookmark, true); err != nil {
		t.Fatal(err)
	}

	err := db.Transaction(ctx, func(ctx context.Context) error {
		if err := actions.SetPublic(ctx, &bookmark, false); err != nil {
			return err
		}
		return errors.New("a later step failed")
	})

	if err == nil {
		t.Fatal("the transaction should fail")
	}
	fresh, _ := model.Find[models.Bookmark](ctx, bookmark.ID)
	if !fresh.IsPublic || fresh.ThumbnailPath == nil || *fresh.ThumbnailPath != "thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg" {
		t.Fatalf("row = public %v, path %v", fresh.IsPublic, fresh.ThumbnailPath)
	}
	client.Disk("local").AssertExists("thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg")
}
