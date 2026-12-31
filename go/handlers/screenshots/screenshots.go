package screenshots

import (
	"go.laravel.com/auth"
	"go.laravel.com/broadcast"
	"go.laravel.com/event"
	"go.laravel.com/model"
	"go.laravel.com/web"

	"app/actions"
	"app/events"
	"app/models"
)

// Store is "다시 시도" on a card whose screenshot failed...
func Store(r *web.Request) *web.Response {
	bookmark, err := model.FromRoute[models.Bookmark](r, "bookmark")
	if err != nil {
		return web.Fail(err)
	}
	if err := auth.Authorize(r, models.ManageBookmark(&bookmark)); err != nil {
		return web.Fail(err)
	}

	if err := actions.QueueScreenshot(r, &bookmark); err != nil {
		return web.Fail(err)
	}
	// The other tabs show the card as pending until BookmarkProcessed arrives.
	if err := event.Dispatch(broadcast.ToOthers(r), events.BookmarkSaved{BookmarkID: bookmark.ID, UserID: bookmark.UserID}); err != nil {
		return web.Fail(err)
	}

	loaded, err := model.Query[models.Bookmark]().With("tags").Find(r, bookmark.ID)
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(loaded.Resource())
}
