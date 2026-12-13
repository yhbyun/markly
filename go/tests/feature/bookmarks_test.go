package feature_test

import (
	"fmt"
	"testing"
	"time"

	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	"app/database/factories"
	"app/models"
	"app/tests"
)

func actingUser(t *testing.T) (*laraveltest.Client, models.User) {
	client := tests.New(t)
	user := client.Create(factories.User)

	return client.ActingAs(&user), user
}

func TestGuestsGet401FromTheAPI(t *testing.T) {
	tests.New(t).GetJSON("/api/bookmarks").AssertUnauthorized()
}

func TestCreatingABookmarkReturnsTheFrontendShape(t *testing.T) {
	client, _ := actingUser(t)

	client.PostJSON("/api/bookmarks", map[string]any{
		"url":        "https://laravel.com/docs",
		"title":      "Laravel docs",
		"faviconUrl": "https://laravel.com/favicon.ico",
		"tags":       []string{" PHP ", "laravel", "php", ""},
		"isFavorite": true,
	}).
		AssertCreated().
		AssertJSON(map[string]any{
			"url":             "https://laravel.com/docs",
			"title":           "Laravel docs",
			"faviconUrl":      "https://laravel.com/favicon.ico",
			"tags":            []any{"php", "laravel"},
			"isFavorite":      true,
			"isPublic":        false,
			"shareUrl":        nil,
			"thumbnailStatus": "pending", // a screenshot is queued (part 5)
		}).
		AssertJSONStructure([]string{"id", "description", "thumbnailUrl", "createdAt", "updatedAt"})
}

func TestValidationMessagesAreKorean(t *testing.T) {
	client, _ := actingUser(t)
	tags := make([]string, 11)
	for i := range tags {
		tags[i] = fmt.Sprintf("tag%d", i)
	}

	client.PostJSON("/api/bookmarks", map[string]any{"url": "ftp://example.com"}).
		AssertUnprocessable().
		AssertInvalidMessage("url", "http(s) URL을 입력해주세요")
	client.PostJSON("/api/bookmarks", map[string]any{"url": "https://example.com", "tags": tags}).
		AssertInvalidMessage("tags", "태그는 최대 10개까지 추가할 수 있습니다")
}

func TestListingIsNewestFirstAndFiltersByTagAndFavorite(t *testing.T) {
	client, user := actingUser(t)
	old := client.Create(factories.Bookmark.For("user", user), func(b *models.Bookmark) {
		b.CreatedAt = time.Now().Add(-24 * time.Hour)
	})
	fresh := client.Create(factories.Bookmark.For("user", user).State(factories.Favorite))
	client.Create(factories.Bookmark) // someone else's
	tag := client.Create(factories.Tag.For("user", user), func(tag *models.Tag) { tag.Name = "php" })
	if err := model.Attach(client.Context(), &old, "tags", tag.ID); err != nil {
		t.Fatal(err)
	}

	client.GetJSON("/api/bookmarks").
		AssertJSONPath("total", 2).
		AssertJSONPath("items.0.id", fresh.ID).
		AssertJSONPath("items.1.id", old.ID)
	client.GetJSON("/api/bookmarks?tag=PHP").AssertJSONPath("total", 1).AssertJSONPath("items.0.id", old.ID)
	client.GetJSON("/api/bookmarks?favorite=1").AssertJSONPath("total", 1).AssertJSONPath("items.0.id", fresh.ID)
}

func TestUpdatingChangesOnlyTheFieldsSent(t *testing.T) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For("user", user), func(b *models.Bookmark) {
		b.Title = "Old"
		b.Description = new("Keep me")
	})
	path := fmt.Sprintf("/api/bookmarks/%d", bookmark.ID)

	client.PatchJSON(path, map[string]any{"title": "New", "tags": []string{"go"}}).
		AssertOK().
		AssertJSON(map[string]any{"title": "New", "description": "Keep me", "tags": []any{"go"}})
	client.PatchJSON(path, map[string]any{"description": nil}).
		AssertJSON(map[string]any{"title": "New", "description": nil})
	client.PatchJSON(path, map[string]any{"title": ""}).
		AssertInvalidMessage("title", "제목을 입력해주세요")
}

func TestTagsNobodyUsesAnyMoreAreDeleted(t *testing.T) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For("user", user))
	path := fmt.Sprintf("/api/bookmarks/%d", bookmark.ID)

	client.PatchJSON(path, map[string]any{"tags": []string{"a", "b"}}).AssertOK()
	client.PatchJSON(path, map[string]any{"tags": []string{"b"}}).AssertOK()
	client.AssertDatabaseCount("tags", 1)

	client.DeleteJSON(path).AssertNoContent()
	client.AssertDatabaseCount("tags", 0)
}

func TestFavoriteToggles(t *testing.T) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For("user", user))
	path := fmt.Sprintf("/api/bookmarks/%d/favorite", bookmark.ID)

	client.PostJSON(path, nil).AssertJSONPath("isFavorite", true)
	client.PostJSON(path, nil).AssertJSONPath("isFavorite", false)
}

func TestSomeoneElsesBookmarkLooksLikeAMissingOne(t *testing.T) {
	client, _ := actingUser(t)
	theirs := client.Create(factories.Bookmark)

	for _, path := range []string{fmt.Sprintf("/api/bookmarks/%d", theirs.ID), "/api/bookmarks/999999"} {
		client.GetJSON(path).AssertNotFound().AssertJSON(map[string]any{"message": "북마크를 찾을 수 없습니다"})
	}
	path := fmt.Sprintf("/api/bookmarks/%d", theirs.ID)
	client.PatchJSON(path, map[string]any{"title": "Mine now"}).AssertNotFound()
	client.DeleteJSON(path).AssertNotFound()
	client.AssertModelExists(&theirs)
}

func TestTagsComeWithCountsMostUsedFirst(t *testing.T) {
	client, user := actingUser(t)
	bookmarks := client.CreateMany(2, factories.Bookmark.For("user", user))
	client.PatchJSON(fmt.Sprintf("/api/bookmarks/%d", bookmarks[0].ID), map[string]any{"tags": []string{"php", "go"}})
	client.PatchJSON(fmt.Sprintf("/api/bookmarks/%d", bookmarks[1].ID), map[string]any{"tags": []string{"php"}})

	client.GetJSON("/api/tags").AssertExactJSON([]any{
		map[string]any{"name": "php", "count": 2},
		map[string]any{"name": "go", "count": 1},
	})
}
