package feature_test

import (
	"testing"

	"app/tests"
)

func TestTheLoginPageRendersTheSharedFrontend(t *testing.T) {
	client := tests.New(t)

	client.Get("/login").
		AssertOK().
		AssertInertia("Login").
		AssertProp("name", "Markly").
		AssertProp("auth.user", nil).
		AssertProp("googleLogin", false)
}

func TestTheHomePageSendsGuestsToLogin(t *testing.T) {
	client := tests.New(t)

	client.Get("/").AssertRedirect("/login")
}
