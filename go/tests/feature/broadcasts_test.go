package feature_test

import (
	"context"
	"errors"
	"fmt"
	"net/url"
	"testing"

	"go.laravel.com/broadcast"
	"go.laravel.com/broadcasttest"
	"go.laravel.com/db"
	"go.laravel.com/event"
	"go.laravel.com/laraveltest"

	"app/database/factories"
	"app/events"
	"app/tests"
)

// Channel authorization. Only a Reverb connection signs subscriptions (with "discard" every
// private channel is refused), so these tests use one.

func reverbClient(t *testing.T) *laraveltest.Client {
	return tests.New(t, laraveltest.Env(map[string]string{
		"BROADCAST_CONNECTION": "reverb",
		"REVERB_APP_ID":        "test-app",
		"REVERB_APP_KEY":       "test-key",
		"REVERB_APP_SECRET":    "test-secret",
	}))
}

func subscribe(client *laraveltest.Client, channel string) int {
	return client.Post("/broadcasting/auth", url.Values{"socket_id": {"1234.5678"}, "channel_name": {channel}}).Status
}

func TestAUserMayListenOnTheirOwnChannel(t *testing.T) {
	client := reverbClient(t)
	user := client.Create(factories.User)

	if status := subscribe(client.ActingAs(&user), fmt.Sprintf("private-users.%d", user.ID)); status != 200 {
		t.Errorf("own channel: got %d, want 200", status)
	}
}

func TestAUserMayNotListenOnSomeoneElsesChannel(t *testing.T) {
	client := reverbClient(t)
	user := client.Create(factories.User)
	other := client.Create(factories.User)

	if status := subscribe(client.ActingAs(&user), fmt.Sprintf("private-users.%d", other.ID)); status != 403 {
		t.Errorf("someone else's channel: got %d, want 403", status)
	}
}

func TestAGuestMayNotListenOnAnyUserChannel(t *testing.T) {
	client := reverbClient(t)
	user := client.Create(factories.User)

	if status := subscribe(client, fmt.Sprintf("private-users.%d", user.ID)); status != 403 {
		t.Errorf("guest: got %d, want 403", status)
	}
}

// What the events send

func TestTheEventsGoToTheOwnersChannelWithTheBookmarkIDOnly(t *testing.T) {
	client := tests.New(t)
	broadcasts := broadcasttest.New(client)
	ctx := client.Context()
	path := "thumbnails/abc.jpg"

	if err := event.Dispatch(ctx, events.BookmarkSaved{BookmarkID: 7, UserID: 3}); err != nil {
		t.Fatal(err)
	}
	if err := event.Dispatch(ctx, events.BookmarkDeleted{BookmarkID: 7, UserID: 3, ThumbnailPath: &path}); err != nil {
		t.Fatal(err)
	}

	for _, b := range broadcasts.Broadcasts() {
		payload := b.Payload()
		if b.Channels[0] != broadcast.Private("users.3") || len(payload) != 1 || payload["id"] != 7.0 {
			t.Errorf("%s went to %v with %v", b.Name, b.Channels, payload)
		}
	}
	if len(broadcasts.Named("BookmarkSaved")) != 1 || len(broadcasts.Named("BookmarkDeleted")) != 1 {
		t.Errorf("names: %v", broadcasts.Broadcasts())
	}
}

// Which requests broadcast, and to whom

func TestAddingABookmarkTellsTheOtherTabsButNotTheOneThatAddedIt(t *testing.T) {
	client, user := actingUser(t)
	broadcasts := broadcasttest.New(client)

	created := client.WithHeader("X-Socket-ID", "1234.5678").
		PostJSON("/api/bookmarks", map[string]any{"url": "https://example.com/a", "title": "A"}).
		AssertCreated().
		JSON[struct {
		ID int64 `json:"id"`
	}]()

	broadcasts.AssertBroadcasted(func(e events.BookmarkSaved, b broadcasttest.Broadcast) bool {
		return e.BookmarkID == created.ID && e.UserID == user.ID && b.Socket == "1234.5678" && b.Queued
	})
}

func TestEditingStarringAndDismissingSuggestionsBroadcastBookmarkSaved(t *testing.T) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For(user))
	broadcasts := broadcasttest.New(client)
	path := fmt.Sprintf("/api/bookmarks/%d", bookmark.ID)

	client.PatchJSON(path, map[string]any{"title": "Renamed"}).AssertOK()
	client.PostJSON(path+"/favorite", nil).AssertOK()
	client.DeleteJSON(path + "/suggested-tags").AssertOK()

	broadcasts.AssertBroadcastedTimes[events.BookmarkSaved](3)
}

func TestDeletingABookmarkBroadcastsBookmarkDeletedToTheOtherTabs(t *testing.T) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For(user))
	broadcasts := broadcasttest.New(client)

	client.WithHeader("X-Socket-ID", "1234.5678").
		DeleteJSON(fmt.Sprintf("/api/bookmarks/%d", bookmark.ID)).
		AssertNoContent()

	broadcasts.AssertBroadcasted(func(e events.BookmarkDeleted, b broadcasttest.Broadcast) bool {
		return e.BookmarkID == bookmark.ID && b.Socket == "1234.5678"
	})
}

func TestWithoutASocketIDEveryTabHearsAboutTheChange(t *testing.T) {
	client, _ := actingUser(t)
	broadcasts := broadcasttest.New(client)

	client.PostJSON("/api/bookmarks", map[string]any{"url": "https://example.com/a", "title": "A"}).AssertCreated()

	broadcasts.AssertBroadcasted(func(_ events.BookmarkSaved, b broadcasttest.Broadcast) bool { return b.Socket == "" })
}

func TestARequestThatFailsChangesNothingAndBroadcastsNothing(t *testing.T) {
	client, _ := actingUser(t)
	other := client.Create(factories.Bookmark.For(client.Create(factories.User)))
	broadcasts := broadcasttest.New(client)

	client.PatchJSON(fmt.Sprintf("/api/bookmarks/%d", other.ID), map[string]any{"title": "Mine now"}).AssertNotFound()

	broadcasts.AssertNothingBroadcasted()
}

func TestARolledBackSaveBroadcastsNothing(t *testing.T) {
	client := tests.New(t)
	broadcasts := broadcasttest.New(client)

	err := db.Transaction(client.Context(), func(ctx context.Context) error {
		if err := event.Dispatch(ctx, events.BookmarkSaved{BookmarkID: 1, UserID: 1}); err != nil {
			return err
		}

		return errors.New("roll back")
	})
	if err == nil {
		t.Fatal("the transaction should have failed")
	}

	broadcasts.AssertNothingBroadcasted()
}
