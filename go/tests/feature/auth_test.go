package feature_test

import (
	"net/url"
	"testing"

	"go.laravel.com/model"

	"app/database/factories"
	"app/models"
	"app/tests"
)

func TestGuestsAreSentToLogin(t *testing.T) {
	tests.New(t).Get("/").AssertRedirect("/login")
}

func TestAUserSignsUpAndLandsOnTheDashboard(t *testing.T) {
	client := tests.New(t)

	client.Post("/signup", url.Values{"email": {" Me@Example.com "}, "password": {"secret-pass"}, "name": {" "}}).
		AssertRedirect("/").
		AssertAuthenticated()

	user, err := model.Query[models.User]().Where("email", "=", "me@example.com").First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	if user.Name != nil {
		t.Errorf("name = %q, want null", *user.Name)
	}

	client.Get("/").AssertInertia("Dashboard").AssertProp("auth.user.email", "me@example.com")
}

func TestSignupRejectsATakenEmailAndAShortPassword(t *testing.T) {
	client := tests.New(t)
	client.Create(factories.User, func(u *models.User) { u.Email = "me@example.com" })

	client.From("/signup").Post("/signup", url.Values{"email": {"ME@example.com"}, "password": {"short"}}).
		AssertRedirect("/signup").
		AssertInvalidMessage("email", "이미 가입된 이메일입니다").
		AssertInvalidMessage("password", "비밀번호는 8자 이상이어야 합니다")
}

func TestAUserLogsInWithEmailAndPassword(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User, func(u *models.User) { u.Email = "me@example.com" })

	client.Post("/login", url.Values{"email": {"ME@example.com"}, "password": {"password"}}).
		AssertRedirect("/").
		AssertAuthenticatedAs(&user).
		AssertCookiePresent("remember_web")
}

func TestAWrongPasswordAndAGoogleOnlyAccountFailTheSameWay(t *testing.T) {
	client := tests.New(t)
	client.Create(factories.User, func(u *models.User) { u.Email = "me@example.com" })
	client.Create(factories.User, func(u *models.User) {
		u.Email = "g@example.com"
		u.Password = nil
		u.GoogleID = new("1")
	})

	for _, login := range [][2]string{{"me@example.com", "wrong-pass"}, {"g@example.com", "anything"}} {
		client.From("/login").Post("/login", url.Values{"email": {login[0]}, "password": {login[1]}}).
			AssertInvalidMessage("email", "이메일 또는 비밀번호가 올바르지 않습니다").
			AssertGuest()
	}
}

func TestLoggingOutEndsTheSession(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)

	client.ActingAs(&user).Post("/logout", nil).AssertRedirect("/login").AssertGuest()
}

func TestLoggedInUsersSkipTheLoginPage(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)

	client.ActingAs(&user).Get("/login").AssertRedirect("/")
}

func TestLoginAttemptsAreThrottled(t *testing.T) {
	client := tests.New(t)
	wrong := url.Values{"email": {"me@example.com"}, "password": {"wrong-pass"}}

	for range 20 {
		client.Post("/login", wrong)
	}

	client.Post("/login", wrong).AssertTooManyRequests()
}
