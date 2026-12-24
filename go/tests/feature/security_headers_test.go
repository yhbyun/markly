package feature_test

import (
	"strings"
	"testing"

	"go.laravel.com/laraveltest"

	"app/tests"
)

func TestPagesCarryTheBasicHeaders(t *testing.T) {
	tests.New(t).Get("/login").
		AssertHeader("X-Content-Type-Options", "nosniff").
		AssertHeader("X-Frame-Options", "SAMEORIGIN").
		AssertHeader("Referrer-Policy", "strict-origin-when-cross-origin").
		AssertHeaderMissing("Content-Security-Policy")
}

func TestProductionAddsAContentSecurityPolicyWithoutThirdPartyScripts(t *testing.T) {
	client := tests.New(t, laraveltest.Env(map[string]string{
		"APP_ENV":   "production",
		"APP_DEBUG": "false",
		// Production answers only APP_URL's host; test requests go to httptest's example.com...
		"APP_URL": "http://example.com",
	}))

	res := client.Get("/login").AssertOK().AssertHeaderContains("Content-Security-Policy", "script-src 'self';")

	csp := res.Header.Get("Content-Security-Policy")
	// Plain http: upgrading would break our own redirects...
	if strings.Contains(csp, "google") || strings.Contains(csp, "upgrade-insecure-requests") {
		t.Fatalf("csp = %q", csp)
	}

	client.Get("https://example.com/login").AssertHeaderContains("Content-Security-Policy", "upgrade-insecure-requests")
}
