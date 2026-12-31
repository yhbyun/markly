package events

import (
	"fmt"

	"go.laravel.com/broadcast"

	"app/models"
)

// BookmarkPageChanged says the page behind a bookmark is new: the bookmark was just saved, or
// its URL changed. Dispatched inside the save's transaction, so listeners run once it commits.
type BookmarkPageChanged struct {
	Bookmark models.Bookmark
}

// BookmarkSaved says a bookmark was added or edited. The owner's other tabs hear about it and
// fetch the bookmark, so the payload is only its id.
type BookmarkSaved struct {
	BookmarkID int64
	UserID     int64
}

func (e BookmarkSaved) BroadcastOn() []broadcast.Channel {
	return []broadcast.Channel{userChannel(e.UserID)}
}

func (e BookmarkSaved) BroadcastWith() any {
	return map[string]any{"id": e.BookmarkID}
}

// BookmarkDeleted says a bookmark is gone. The row no longer exists, so the event carries what
// listeners need.
type BookmarkDeleted struct {
	BookmarkID    int64
	UserID        int64
	ThumbnailPath *string
}

func (e BookmarkDeleted) BroadcastOn() []broadcast.Channel {
	return []broadcast.Channel{userChannel(e.UserID)}
}

// BroadcastWith sends the id only; the file path stays on the server.
func (e BookmarkDeleted) BroadcastWith() any {
	return map[string]any{"id": e.BookmarkID}
}

// userChannel is the private channel each user's dashboard tabs listen on.
func userChannel(userID int64) broadcast.Channel {
	return broadcast.Private(fmt.Sprintf("users.%d", userID))
}
