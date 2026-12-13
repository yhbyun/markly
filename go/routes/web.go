package routes

import (
	"net/http"

	"go.laravel.com/config"
	"go.laravel.com/routing"
	"go.laravel.com/web"
)

func Web(route *routing.Router, cfg *config.Config) {
	// Part 1 only wires the frontend: the forms start working in part 2...
	route.Redirect("/", "/login")
	route.Inertia("/login", "Login")
	route.Inertia("/signup", "Signup")

	route.Fallback(func(*web.Request) *web.Response {
		return web.Abort(http.StatusNotFound)
	})
}
