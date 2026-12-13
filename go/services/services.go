package services

import (
	"context"

	laravel "go.laravel.com"
	"go.laravel.com/config"

	"app/support/fetch"
)

type Services struct {
	// Fetcher gets user-supplied URLs with the SSRF checks...
	Fetcher *fetch.Fetcher

	// Whether Google OAuth credentials are configured: the login page shows the button only then...
	GoogleLogin bool
}

func New(env *config.Env, app *laravel.App) Services {
	return Services{
		Fetcher:     fetch.New(fetch.DefaultPolicy()),
		GoogleLogin: env.String("GOOGLE_CLIENT_ID", "") != "" && env.String("GOOGLE_CLIENT_SECRET", "") != "",
	}
}

func From(ctx context.Context) *Services {
	return laravel.ServicesOf[*Services](ctx)
}
