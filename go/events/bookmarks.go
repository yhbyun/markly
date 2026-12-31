package events

import "app/models"

// BookmarkPageChanged says the page behind a bookmark is new: the bookmark was just saved, or
// its URL changed. Dispatched inside the save's transaction, so listeners run once it commits.
type BookmarkPageChanged struct {
	Bookmark models.Bookmark
}

// BookmarkDeleted says a bookmark is gone. The row no longer exists, so the event carries what
// listeners need.
type BookmarkDeleted struct {
	BookmarkID    int64
	UserID        int64
	ThumbnailPath *string
}
