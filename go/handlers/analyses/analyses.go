// Package analyses queues the AI summary and tag suggestions of a bookmark.
package analyses

import (
	"net/http"

	"go.laravel.com/auth"
	"go.laravel.com/broadcast"
	"go.laravel.com/db"
	"go.laravel.com/event"
	"go.laravel.com/model"
	"go.laravel.com/web"

	"app/actions"
	"app/events"
	"app/models"
	"app/support/aibudget"
)

// Store is "다시 분석" on a card: a fresh summary and fresh tag suggestions, made in the background.
func Store(r *web.Request) *web.Response {
	bookmark, err := owned(r)
	if err != nil {
		return web.Fail(err)
	}
	queued, err := actions.QueueAnalysis(r, &bookmark)
	if err != nil {
		return web.Fail(err)
	}
	if !queued {
		return web.Abortf(http.StatusTooManyRequests, aibudget.Message)
	}
	// The other tabs show the card as pending until BookmarkProcessed arrives.
	if err := event.Dispatch(broadcast.ToOthers(r), events.BookmarkSaved{BookmarkID: bookmark.ID, UserID: bookmark.UserID}); err != nil {
		return web.Fail(err)
	}

	return load(r, bookmark.ID).WithStatus(http.StatusAccepted)
}

// DestroySuggestions closes the suggestion chips on a card.
func DestroySuggestions(r *web.Request) *web.Response {
	bookmark, err := owned(r)
	if err != nil {
		return web.Fail(err)
	}
	if err := model.Update(r, &bookmark, db.Values{"suggested_tags": nil}); err != nil {
		return web.Fail(err)
	}
	if err := event.Dispatch(broadcast.ToOthers(r), events.BookmarkSaved{BookmarkID: bookmark.ID, UserID: bookmark.UserID}); err != nil {
		return web.Fail(err)
	}

	return load(r, bookmark.ID)
}

func owned(r *web.Request) (models.Bookmark, error) {
	bookmark, err := model.FromRoute[models.Bookmark](r, "bookmark")
	if err != nil {
		return bookmark, err
	}

	return bookmark, auth.Authorize(r, models.ManageBookmark(&bookmark))
}

func load(r *web.Request, id int64) *web.Response {
	bookmark, err := model.Query[models.Bookmark]().With("tags").Find(r, id)
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(bookmark.Resource())
}
