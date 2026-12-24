package shares

import (
	"net/http"

	"go.laravel.com/db"
	"go.laravel.com/inertia"
	"go.laravel.com/model"
	"go.laravel.com/web"

	"app/models"
)

// Show lets anyone with the link see the bookmark, and none of the owner's other data...
func Show(r *web.Request) *web.Response {
	bookmark, err := model.Query[models.Bookmark]().
		With("tags", "user").
		Where("share_token", "=", r.PathValue("token")).
		Where("is_public", "=", true).
		First(r)
	if db.IsNotFound(err) {
		return web.Abort(http.StatusNotFound)
	}
	if err != nil {
		return web.Fail(err)
	}

	return inertia.Render("SharedBookmark", inertia.Props{
		"bookmark": bookmark.Public(),
		"owner":    map[string]any{"name": bookmark.User.Name},
	})
}
