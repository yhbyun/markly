package feature_test

import (
	"strconv"
	"strings"
	"testing"
	"time"

	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/notificationtest"

	"app/database/factories"
	"app/models"
	"app/notifications"
	"app/tests"
)

// optedOut creates a user with the digest off. Create leaves a false out (the field has the
// default tag), so the user is created and then updated.
func optedOut(t *testing.T, client *laraveltest.Client) models.User {
	t.Helper()
	user := client.Create(factories.User)
	if err := model.Update(client.Context(), &user, db.Values{"weekly_digest": false}); err != nil {
		t.Fatal(err)
	}

	return user
}

func savedDaysAgo(client *laraveltest.Client, user models.User, days int, states ...func(*models.Bookmark)) models.Bookmark {
	return client.Create(factories.Bookmark, append([]func(*models.Bookmark){func(b *models.Bookmark) {
		b.UserID = user.ID
		b.CreatedAt = time.Now().Add(-time.Duration(days) * 24 * time.Hour)
	}}, states...)...)
}

// unsubscribeLink is the signed link from the mail. The signature covers the host too, so the
// test requests the whole URL, not only its path.
func unsubscribeLink(t *testing.T, client *laraveltest.Client, user models.User) string {
	t.Helper()
	link, err := notifications.UnsubscribeURL(client.Context(), &user)
	if err != nil {
		t.Fatal(err)
	}

	return link
}

func TestTheCommandQueuesADigestOnlyForUsersWhoSavedSomethingThisWeekAndWantOne(t *testing.T) {
	client := tests.New(t)
	sent := notificationtest.New(client)
	active := client.Create(factories.User)
	idle := client.Create(factories.User)
	off := optedOut(t, client)
	savedDaysAgo(client, active, 2)
	savedDaysAgo(client, idle, 10)
	savedDaysAgo(client, off, 1)

	client.Command("markly:send-digests").AssertSuccessful().AssertOutputContains("Queued 1 digest(s).")

	sent.AssertSentTo(&active, func(digest notificationtest.Sent[notifications.WeeklyDigest]) bool {
		return digest.Queued && digest.Mail != nil
	})
	sent.AssertNotSentTo[notifications.WeeklyDigest](&idle)
	sent.AssertNotSentTo[notifications.WeeklyDigest](&off)
	sent.AssertSentTimes[notifications.WeeklyDigest](1)
}

func TestTheMailListsThisWeeksBookmarksNewestFirstWithTheirSummaries(t *testing.T) {
	client := tests.New(t)
	sent := notificationtest.New(client)
	user := client.Create(factories.User)
	savedDaysAgo(client, user, 9, func(b *models.Bookmark) { b.Title = "Old post" })
	savedDaysAgo(client, user, 3, func(b *models.Bookmark) {
		b.Title, b.URL, b.Summary = "Queues", "https://laravel.com/docs/queues", new("큐 문서")
	})
	savedDaysAgo(client, user, 1, func(b *models.Bookmark) { b.Title, b.URL = "Octane", "https://laravel.com/docs/octane" })

	client.Command("markly:send-digests").AssertSuccessful()

	digest := sent.Sent[notifications.WeeklyDigest]()[0]
	html := digest.Mail.HTML
	if digest.Mail.Subject != "이번 주에 저장한 북마크 2개" {
		t.Fatalf("subject = %q", digest.Mail.Subject)
	}
	octane, queues := strings.Index(html, "https://laravel.com/docs/octane"), strings.Index(html, "https://laravel.com/docs/queues")
	if octane < 0 || queues < 0 || octane > queues {
		t.Fatalf("want Octane before Queues in\n%s", html)
	}
	for _, want := range []string{"큐 문서", "Markly 열기", "수신 거부"} {
		if !strings.Contains(html, want) {
			t.Errorf("mail is missing %q", want)
		}
	}
	if strings.Contains(html, "Old post") {
		t.Error("mail lists a bookmark from before the week")
	}
	if !strings.Contains(html, unsubscribeLink(t, client, user)) {
		t.Error("mail is missing the signed unsubscribe link")
	}
	if !strings.Contains(digest.Mail.Text, "지난 한 주의 북마크예요") || !strings.Contains(digest.Mail.Text, "큐 문서") {
		t.Errorf("text body = %q", digest.Mail.Text)
	}
}

func TestTheMailShowsTenBookmarksAndCountsTheRest(t *testing.T) {
	client := tests.New(t)
	sent := notificationtest.New(client)
	user := client.Create(factories.User)
	for range 12 {
		savedDaysAgo(client, user, 1)
	}

	client.Command("markly:send-digests").AssertSuccessful()

	digest := sent.Sent[notifications.WeeklyDigest]()[0]
	if len(digest.Notification.Bookmarks) != 10 || digest.Notification.Total != 12 {
		t.Fatalf("bookmarks = %d, total = %d", len(digest.Notification.Bookmarks), digest.Notification.Total)
	}
	if digest.Mail.Subject != "이번 주에 저장한 북마크 12개" || !strings.Contains(digest.Mail.HTML, "외 2개는 Markly에서 볼 수 있어요.") {
		t.Fatalf("subject %q, html\n%s", digest.Mail.Subject, digest.Mail.HTML)
	}
}

func TestTheDigestRunsOnMondayAtMidnightUTC(t *testing.T) {
	client := tests.New(t)

	client.Command("schedule:list").AssertSuccessful().AssertOutputContains("markly:send-digests            0 0 * * 1")
}

func TestTheUserMenuSwitchTurnsTheDigestOffAndOn(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	acting := client.ActingAs(&user)

	acting.PatchJSON("/api/digest", map[string]any{"enabled": false}).AssertOK().AssertJSON(map[string]any{"weeklyDigest": false})
	client.AssertDatabaseHas("users", map[string]any{"id": user.ID, "weekly_digest": false})

	acting.PatchJSON("/api/digest", map[string]any{"enabled": true}).AssertOK().AssertJSON(map[string]any{"weeklyDigest": true})
	acting.PatchJSON("/api/digest", map[string]any{}).AssertUnprocessable()
	acting.PatchJSON("/api/digest", map[string]any{"enabled": "sometimes"}).AssertUnprocessable()
}

func TestTheSwitchNeedsASignedInUser(t *testing.T) {
	client := tests.New(t)

	client.PatchJSON("/api/digest", map[string]any{"enabled": false}).AssertUnauthorized()
}

func TestTheSignedLinkAsksFirstAndTheButtonUnsubscribesSignedOut(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	path := unsubscribeLink(t, client, user)

	client.Get(path).AssertOK().AssertInertia("Unsubscribe").AssertProp("email", user.Email).AssertProp("unsubscribed", false)
	client.AssertDatabaseHas("users", map[string]any{"id": user.ID, "weekly_digest": true})

	client.PostJSON(path, nil).AssertNoContent()
	client.AssertDatabaseHas("users", map[string]any{"id": user.ID, "weekly_digest": false})
	client.Get(path).AssertInertia("Unsubscribe").AssertProp("unsubscribed", true)
}

func TestALinkWithoutAValidSignatureOrForAnotherUserIsRefused(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)
	other := client.Create(factories.User)
	path := unsubscribeLink(t, client, user)
	unsigned, _, _ := strings.Cut(path, "?")

	client.Get(unsigned).AssertForbidden()
	otherPath := strings.Replace(path, "/"+strconv.FormatInt(user.ID, 10)+"?", "/"+strconv.FormatInt(other.ID, 10)+"?", 1)
	client.PostJSON(otherPath, nil).AssertForbidden()
	client.PostJSON(path+"x", nil).AssertForbidden()

	for _, id := range []int64{user.ID, other.ID} {
		fresh, err := model.Find[models.User](client.Context(), id)
		if err != nil {
			t.Fatal(err)
		}
		if !fresh.WeeklyDigest {
			t.Errorf("user %d was unsubscribed", id)
		}
	}
}

func TestANewUserGetsTheDigest(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)

	if !user.WeeklyDigest {
		t.Fatal("a new user starts with the digest off")
	}
}

func TestTheSharedUserPropsCarryTheDigestSetting(t *testing.T) {
	client := tests.New(t)
	user := optedOut(t, client)

	client.ActingAs(&user).Get("/").AssertInertia("Dashboard").AssertProp("auth.user.weeklyDigest", false)
}
