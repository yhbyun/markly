package favorites

import (
	"go.laravel.com/auth"
	"go.laravel.com/broadcast"
	"go.laravel.com/db"
	"go.laravel.com/event"
	"go.laravel.com/model"
	"go.laravel.com/web"

	"app/events"
	"app/models"
)

// Store toggles the star on a bookmark...
func Store(r *web.Request) *web.Response {
	bookmark, err := model.FromRoute[models.Bookmark](r, "bookmark")
	if err != nil {
		return web.Fail(err)
	}
	if err := auth.Authorize(r, models.ManageBookmark(&bookmark)); err != nil {
		return web.Fail(err)
	}

	if err := model.Update(r, &bookmark, db.Values{"is_favorite": !bookmark.IsFavorite}); err != nil {
		return web.Fail(err)
	}
	if err := event.Dispatch(broadcast.ToOthers(r), events.BookmarkSaved{BookmarkID: bookmark.ID, UserID: bookmark.UserID}); err != nil {
		return web.Fail(err)
	}

	loaded, err := model.Query[models.Bookmark]().With("tags").Find(r, bookmark.ID)
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(loaded.Resource())
}
