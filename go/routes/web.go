package routes

import (
	"net/http"

	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/middleware"
	"go.laravel.com/routing"
	"go.laravel.com/web"

	"app/handlers/registrations"
	"app/handlers/sessions"
	"app/handlers/sociallogin"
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
	})

	route.Fallback(func(*web.Request) *web.Response {
		return web.Abort(http.StatusNotFound)
	})
}
