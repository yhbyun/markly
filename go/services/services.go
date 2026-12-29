package services

import (
	"context"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/config"

	"app/support/fetch"
	"app/support/screenshot"
)

type Services struct {
	// Fetcher gets user-supplied URLs with the SSRF checks...
	Fetcher *fetch.Fetcher
	// Screenshots takes the bookmark thumbnails with headless Chromium...
	Screenshots *screenshot.Taker

	// Tokens (input plus output) each user may spend on model calls in any 24 hours; past it,
	// questions and page analyses wait. See support/aibudget.
	AITokensPerDay int

	// Whether Google OAuth credentials are configured: the login page shows the button only then...
	GoogleLogin bool
}

func New(env *config.Env, app *laravel.App) Services {
	return Services{
		Fetcher: fetch.New(fetch.DefaultPolicy()),
		Screenshots: &screenshot.Taker{
			Policy:         fetch.DefaultPolicy(),
			ChromiumPath:   env.String("CHROMIUM_PATH", ""),
			AllowNoSandbox: env.Bool("SCREENSHOT_ALLOW_NO_SANDBOX", false),
			Timeout:        25 * time.Second,
			MaxBytes:       64 << 20,
			MaxSockets:     32,
		},
		AITokensPerDay: env.Int("AI_TOKENS_PER_DAY", 100_000),
		GoogleLogin:    env.String("GOOGLE_CLIENT_ID", "") != "" && env.String("GOOGLE_CLIENT_SECRET", "") != "",
	}
}

func From(ctx context.Context) *Services {
	return laravel.ServicesOf[*Services](ctx)
}
