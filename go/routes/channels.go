package routes

import (
	"strconv"

	"go.laravel.com/routing"
	"go.laravel.com/web"

	"app/models"
)

func Channels(channel *routing.Channels) {
	// Each user's dashboard tabs listen here for changes made in their other tabs.
	channel.Private("users.{id}", func(r *web.Request, user *models.User) (bool, error) {
		return strconv.FormatInt(user.ID, 10) == r.PathValue("id"), nil
	})
}
