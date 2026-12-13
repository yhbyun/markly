package routes

import (
	"go.laravel.com/config"
	"go.laravel.com/routing"
)

// The dashboard's JSON API lives in web.go, on the session and CSRF protection of the pages...
func API(route *routing.Router, cfg *config.Config) {}
