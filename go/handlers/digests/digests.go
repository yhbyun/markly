// Package digests turns the weekly digest mail on and off.
package digests

import (
	"go.laravel.com/db"
	"go.laravel.com/inertia"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"app/models"
)

type Setting struct {
	Enabled *bool `json:"enabled"`
}

func (f *Setting) Rules() validation.Rules {
	return validation.For(f, rule.Field(&f.Enabled, rule.Required))
}

// Update is the switch in the user menu.
func Update(r *web.Request) *web.Response {
	form, err := r.Validate[Setting]()
	if err != nil {
		return web.Fail(err)
	}
	user := models.CurrentUser(r)
	if err := model.Update(r, user, db.Values{"weekly_digest": *form.Enabled}); err != nil {
		return web.Fail(err)
	}

	return web.JSON(map[string]bool{"weeklyDigest": user.WeeklyDigest})
}

// Show is the link in the mail. It only asks: mail scanners open links to check them, and a GET
// that unsubscribed would turn the digest off before the user read it.
func Show(r *web.Request) *web.Response {
	user, err := model.FromRoute[models.User](r)
	if err != nil {
		return web.Fail(err)
	}

	return inertia.Render("Unsubscribe", inertia.Props{"email": user.Email, "unsubscribed": !user.WeeklyDigest})
}

// Destroy is the button on that page, which posts to the same signed URL.
func Destroy(r *web.Request) *web.Response {
	user, err := model.FromRoute[models.User](r)
	if err != nil {
		return web.Fail(err)
	}
	if err := model.Update(r, &user, db.Values{"weekly_digest": false}); err != nil {
		return web.Fail(err)
	}

	return web.NoContent()
}
