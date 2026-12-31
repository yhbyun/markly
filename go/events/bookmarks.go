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

// BroadcastQueue puts the broadcast on a queue of its own, which the worker empties first: on the
// default queue it would wait behind the screenshot and analysis jobs the same save queued.
func (BookmarkSaved) BroadcastQueue() (connection, queue string) {
	return "", broadcastsQueue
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

// BroadcastQueue: see BookmarkSaved.
func (BookmarkDeleted) BroadcastQueue() (connection, queue string) {
	return "", broadcastsQueue
}

// BookmarkProcessed says a queue worker finished a bookmark's screenshot or AI analysis, or gave
// up on it. Every open tab of the owner hears about it, including the one that saved the
// bookmark, and fetches the bookmark again.
//
// Queued like the other broadcasts, not published from inside the job: if Reverb is down, only
// the broadcast job fails, and the screenshot or summary the job just stored stays.
type BookmarkProcessed struct {
	BookmarkID int64
	UserID     int64
}

func (e BookmarkProcessed) BroadcastOn() []broadcast.Channel {
	return []broadcast.Channel{userChannel(e.UserID)}
}

func (e BookmarkProcessed) BroadcastWith() any {
	return map[string]any{"id": e.BookmarkID}
}

// BroadcastQueue: see BookmarkSaved.
func (BookmarkProcessed) BroadcastQueue() (connection, queue string) {
	return "", broadcastsQueue
}

// broadcastsQueue is the queue broadcasts go on. Run the worker with --queue=broadcasts,default.
const broadcastsQueue = "broadcasts"

// userChannel is the private channel each user's dashboard tabs listen on.
func userChannel(userID int64) broadcast.Channel {
	return broadcast.Private(fmt.Sprintf("users.%d", userID))
}
