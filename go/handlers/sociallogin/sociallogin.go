package sociallogin

import (
	"context"
	"errors"
	"log/slog"

	"go.laravel.com/auth"
	"go.laravel.com/auth/social"
	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/web"

	"app/models"
)

func Redirect(r *web.Request) *web.Response {
	return social.Redirect(r, social.Google)
}

func Callback(r *web.Request) *web.Response {
	profile, err := social.User(r, social.Google)
	if err != nil {
		// Cancelled consent, an old callback URL, or Google failing: back to the form, not an error page...
		if !errors.Is(err, social.ErrDenied) {
			slog.WarnContext(r, "google login failed", "error", err)
		}

		return failed("Google 로그인에 실패했습니다. 다시 시도해주세요")
	}

	user, err := findOrCreate(r, profile)
	if err != nil {
		return web.Fail(err)
	}
	if user == nil {
		return failed("Google 계정의 이메일이 인증되지 않았습니다. 이메일로 로그인하거나 가입해주세요")
	}

	if err := auth.Login(r, user, true); err != nil {
		return web.Fail(err)
	}

	return auth.RedirectIntended("/")
}

// findOrCreate matches the Google account first, then a verified email; never an unverified one...
func findOrCreate(ctx context.Context, profile *social.Profile) (*models.User, error) {
	linked, err := model.Query[models.User]().Where("google_id", "=", profile.ID).First(ctx)
	if err == nil {
		return &linked, nil
	}
	if !db.IsNotFound(err) {
		return nil, err
	}

	email := profile.VerifiedEmail()
	if email == "" {
		return nil, nil
	}

	user, err := model.Query[models.User]().Where("email", "=", email).First(ctx)
	if db.IsNotFound(err) {
		now := date.Now(ctx)
		user = models.User{
			Email:           email,
			Name:            nonEmpty(profile.Name),
			AvatarURL:       nonEmpty(profile.Avatar),
			GoogleID:        &profile.ID,
			EmailVerifiedAt: &now,
		}

		return &user, model.Create(ctx, &user)
	}
	if err != nil {
		return nil, err
	}

	values := db.Values{"google_id": profile.ID}
	// We never verified this address: whoever signed up with it may not own it, so their
	// password goes, and with it every session made with that password...
	if user.EmailVerifiedAt == nil {
		values["password"] = nil
		values["email_verified_at"] = date.Now(ctx)
	}
	if user.Name == nil {
		values["name"] = nonEmpty(profile.Name)
	}
	if user.AvatarURL == nil {
		values["avatar_url"] = nonEmpty(profile.Avatar)
	}

	return &user, model.Update(ctx, &user, values)
}

func failed(message string) *web.Response {
	return web.Redirect("/login").WithError("email", message)
}

func nonEmpty(value string) *string {
	if value == "" {
		return nil
	}

	return &value
}
