package feature_test

import (
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/model"

	"app/database/factories"
	"app/models"
	"app/tests"
)

func TestABookmarkBelongsToManyTagsAndBack(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	bookmark := client.Create(factories.Bookmark.For("user", user))
	tags := client.CreateMany(2, factories.Tag.For("user", user))

	if err := model.Attach(client.Context(), &bookmark, "tags", tags[0].ID, tags[1].ID); err != nil {
		t.Fatal(err)
	}

	loaded, err := model.Query[models.Bookmark]().With("tags").Find(client.Context(), bookmark.ID)
	if err != nil {
		t.Fatal(err)
	}
	if len(loaded.Tags) != 2 {
		t.Fatalf("got %d tags, want 2", len(loaded.Tags))
	}

	back, err := model.Query[models.Tag]().With("bookmarks").Find(client.Context(), tags[0].ID)
	if err != nil {
		t.Fatal(err)
	}
	if len(back.Bookmarks) != 1 || back.Bookmarks[0].ID != bookmark.ID {
		t.Fatalf("tag's bookmarks = %+v", back.Bookmarks)
	}
}

func TestTagNamesAreUniquePerUser(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	other := client.Create(factories.User)

	client.Create(factories.Tag.For("user", user), func(tag *models.Tag) { tag.Name = "php" })
	client.Create(factories.Tag.For("user", other), func(tag *models.Tag) { tag.Name = "php" })

	err := model.Create(client.Context(), &models.Tag{UserID: user.ID, Name: "php"})
	if !db.IsUniqueViolation(err) {
		t.Fatalf("got %v, want a unique violation", err)
	}
}

func TestDeletingAUserDeletesTheirBookmarksTagsAndLinks(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	bookmark := client.Create(factories.Bookmark.For("user", user))
	tag := client.Create(factories.Tag.For("user", user))
	if err := model.Attach(client.Context(), &bookmark, "tags", tag.ID); err != nil {
		t.Fatal(err)
	}

	if err := model.Delete(client.Context(), &user); err != nil {
		t.Fatal(err)
	}

	client.AssertDatabaseCount("bookmarks", 0)
	client.AssertDatabaseCount("tags", 0)
	client.AssertDatabaseCount("bookmark_tag", 0)
}

func TestAGoogleOnlyUserHasNoPassword(t *testing.T) {
	client := tests.New(t)

	user := client.Create(factories.User, func(user *models.User) {
		user.Password = nil
		user.GoogleID = new("1234")
	})

	fresh, err := model.Find[models.User](client.Context(), user.ID)
	if err != nil {
		t.Fatal(err)
	}
	if fresh.Password != nil {
		t.Fatal("expected no password")
	}
}
