package feature_test

import (
	"testing"

	"go.laravel.com/auth/social"
	"go.laravel.com/model"

	"app/database/factories"
	"app/models"
	"app/tests"
)

func googleProfile(verified bool) *social.Profile {
	return &social.Profile{
		ID:            "g-123",
		Name:          "Google Person",
		Email:         "person@gmail.com",
		EmailVerified: verified,
		Avatar:        "https://example.com/a.png",
	}
}

func TestTheRedirectGoesToGoogle(t *testing.T) {
	client := tests.New(t)

	client.FakeSocial(social.Google, googleProfile(true)).
		Get("/auth/google/redirect").
		AssertRedirect("https://social.fake/google/authorize")
}

func TestANewGoogleUserGetsAnAccountWithoutAPassword(t *testing.T) {
	client := tests.New(t)

	client.FakeSocial(social.Google, googleProfile(true)).Get("/auth/google/callback").AssertRedirect("/")

	user, err := model.Query[models.User]().Where("email", "=", "person@gmail.com").First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	if user.Password != nil || user.GoogleID == nil || *user.GoogleID != "g-123" {
		t.Fatalf("user = %+v", user)
	}
	client.Get("/").AssertOK()
}

func TestAVerifiedGoogleEmailLinksTheAccountAndDropsAnUnverifiedPassword(t *testing.T) {
	client := tests.New(t)
	existing := client.Create(factories.User, func(u *models.User) {
		u.Email = "person@gmail.com"
		u.Name = new("Kept")
		u.EmailVerifiedAt = nil
	})

	client.FakeSocial(social.Google, googleProfile(true)).Get("/auth/google/callback").AssertRedirect("/")

	linked, err := model.Find[models.User](client.Context(), existing.ID)
	if err != nil {
		t.Fatal(err)
	}
	if *linked.GoogleID != "g-123" || *linked.Name != "Kept" || *linked.AvatarURL != "https://example.com/a.png" {
		t.Fatalf("linked = %+v", linked)
	}
	// Whoever set that password never proved they own the address...
	if linked.Password != nil || linked.EmailVerifiedAt == nil {
		t.Fatal("expected the unverified password to be removed and the email marked verified")
	}
	client.AssertDatabaseCount("users", 1)
}

func TestAnUnverifiedGoogleEmailNeverTakesOverAnAccount(t *testing.T) {
	client := tests.New(t)
	existing := client.Create(factories.User, func(u *models.User) { u.Email = "person@gmail.com" })

	client.FakeSocial(social.Google, googleProfile(false)).Get("/auth/google/callback").
		AssertRedirect("/login").
		AssertInvalid("email").
		AssertGuest()

	fresh, err := model.Find[models.User](client.Context(), existing.ID)
	if err != nil {
		t.Fatal(err)
	}
	if fresh.GoogleID != nil {
		t.Fatal("account was linked")
	}
}

func TestAnUnverifiedGoogleEmailGetsNoAccount(t *testing.T) {
	client := tests.New(t)

	client.FakeSocial(social.Google, googleProfile(false)).Get("/auth/google/callback").
		AssertRedirect("/login").
		AssertInvalidMessage("email", "Google 계정의 이메일이 인증되지 않았습니다. 이메일로 로그인하거나 가입해주세요").
		AssertGuest()

	client.AssertDatabaseCount("users", 0)
}

func TestCancellingAtGoogleGoesBackToLogin(t *testing.T) {
	client := tests.New(t)

	client.FakeSocialDenied(social.Google).Get("/auth/google/callback").AssertRedirect("/login").AssertInvalid("email")
}

func TestTheLoginPageShowsTheGoogleButtonOnlyWhenConfigured(t *testing.T) {
	tests.New(t).Get("/login").AssertProp("googleLogin", false)

	client := tests.New(t)
	client.Get("/login") // build the app first...
	services := servicesOf(client)
	services.GoogleLogin = true
	client.Get("/login").AssertProp("googleLogin", true)
}
