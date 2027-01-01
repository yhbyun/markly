package routes

import (
	"net/http"

	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/middleware"
	"go.laravel.com/rate"
	"go.laravel.com/routing"
	"go.laravel.com/web"

	"app/handlers/analyses"
	"app/handlers/asks"
	"app/handlers/bookmarks"
	"app/handlers/digests"
	"app/handlers/favorites"
	"app/handlers/pagemeta"
	"app/handlers/registrations"
	"app/handlers/screenshots"
	"app/handlers/sessions"
	"app/handlers/shares"
	"app/handlers/slackhooks"
	"app/handlers/sociallogin"
	"app/handlers/tags"
	"app/handlers/thumbnails"
)

func Web(route *routing.Router, cfg *config.Config) {
	route.Middleware(auth.RedirectIfAuthenticated{}).Group(func(route *routing.Router) {
		route.Get("/login", sessions.Create).Name("login")
		route.Get("/signup", registrations.Create)
		route.Get("/auth/google/redirect", sociallogin.Redirect)
		route.Get("/auth/google/callback", sociallogin.Callback)

		// Only the credential-checking endpoints are throttled, per IP...
		route.Middleware(middleware.ThrottlePerMinute(20)).Group(func(route *routing.Router) {
			route.Post("/login", sessions.Store)
			route.Post("/signup", registrations.Store)
		})
	})

	route.Middleware(auth.Authenticate{}).Group(func(route *routing.Router) {
		route.Inertia("/", "Dashboard").Name("home")
		route.Post("/logout", sessions.Destroy)

		// JSON API for the dashboard, on the same session and CSRF protection as the pages. Errors
		// are JSON even for a request that asks for an event stream...
		route.Prefix("/api").JSON().Group(func(route *routing.Router) {
			route.Get("/bookmarks", bookmarks.Index)
			route.Post("/bookmarks", bookmarks.Store).Middleware(middleware.ThrottlePerMinute(60))
			route.Get("/bookmarks/{bookmark}", bookmarks.Show)
			route.Patch("/bookmarks/{bookmark}", bookmarks.Update)
			route.Delete("/bookmarks/{bookmark}", bookmarks.Destroy)
			route.Post("/bookmarks/{bookmark}/favorite", favorites.Store)
			route.Post("/bookmarks/{bookmark}/screenshot", screenshots.Store).Middleware(middleware.ThrottlePerMinute(10))
			// Each analysis is two paid model calls, made by a queue worker.
			route.Post("/bookmarks/{bookmark}/analysis", analyses.Store).
				Middleware(middleware.Throttle{Limit: rate.PerMinute(10), Bucket: "analyses"})
			route.Delete("/bookmarks/{bookmark}/suggested-tags", analyses.DestroySuggestions)
			route.Get("/tags", tags.Index)
			// One question is up to five model calls.
			route.Post("/ask", asks.Store).
				Middleware(middleware.Throttle{Limit: rate.PerMinute(10), Bucket: "asks"})
			route.Post("/ask/queued", asks.Queue).
				Middleware(middleware.Throttle{Limit: rate.PerMinute(10), Bucket: "asks"})
			route.Get("/ai/usage", asks.Usage)
			route.Patch("/digest", digests.Update)
			route.Put("/slack", slackhooks.Update)
			route.Delete("/slack", slackhooks.Destroy)
			route.Post("/slack/test", slackhooks.Test).
				Middleware(middleware.Throttle{Limit: rate.PerMinute(5), Bucket: "slack-test"})
			route.Post("/meta", pagemeta.Store).Middleware(middleware.ThrottlePerMinute(30))
		})
	})

	// The unsubscribe link in the digest mail works signed out; the signature stands in for a login.
	route.Middleware(middleware.ValidateSignature{}, middleware.ThrottlePerMinute(20)).Group(func(route *routing.Router) {
		route.Get("/digest/unsubscribe/{user}", digests.Show).Name("digest.unsubscribe")
		route.Post("/digest/unsubscribe/{user}", digests.Destroy)
	})

	// No constraint: a mistyped link should reach the handler and get the Inertia error page.
	route.Get("/s/{token}", shares.Show)
	route.Get("/thumbnails/{file}", thumbnails.Show).Where("file", routing.Matches(`[A-Za-z0-9]{22}\.jpg`))

	route.Fallback(func(*web.Request) *web.Response {
		return web.Abort(http.StatusNotFound)
	})
}
