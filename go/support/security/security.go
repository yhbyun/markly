// Package security adds the browser-side defences that Laravel's built-in SecurityHeaders
// (X-Frame-Options, nosniff) leaves to the application...
package security

import (
	"strings"

	"go.laravel.com/config"
	"go.laravel.com/web"
)

var policy = []string{
	"default-src 'self'",
	"base-uri 'self'",
	"form-action 'self'",
	"frame-ancestors 'self'",
	"object-src 'none'",
	"script-src 'self'",
	// React sets style attributes (card colours)...
	"style-src 'self' 'unsafe-inline'",
	"font-src 'self' https: data:",
	// Favicons of saved pages come from anywhere...
	"img-src 'self' data: https: http:",
	"connect-src 'self'",
}

// Headers adds a referrer policy everywhere and, in production, a Content Security Policy (Vite's dev
// server serves scripts from another origin). Nothing from Google: the login is a server redirect...
type Headers struct{}

func (Headers) Handle(r *web.Request, next web.Next) *web.Response {
	res := next(r).WithHeader("Referrer-Policy", "strict-origin-when-cross-origin")
	if config.From(r).App.Env != config.Production {
		return res
	}

	csp := policy
	// Only over https: on plain http the browser would rewrite our own redirects to https and fail...
	if r.IsSecure() {
		csp = append(csp[:len(csp):len(csp)], "upgrade-insecure-requests")
	}

	return res.WithHeader("Content-Security-Policy", strings.Join(csp, "; "))
}
