package feature_test

import (
	"encoding/json"
	"strings"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/httpclienttest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/notification"

	"app/database/factories"
	"app/models"
	"app/notifications"
	"app/tests"
)

const webhook = "https://hooks.slack.com/services/T000/B000/secret"

// slackUser creates a user and saves a webhook, encrypted by the update like the dialog's.
func slackUser(t *testing.T, client *laraveltest.Client) models.User {
	t.Helper()
	user := client.Create(factories.User)
	if err := model.Update(client.Context(), &user, db.Values{"slack_webhook_url": webhook}); err != nil {
		t.Fatal(err)
	}

	client.Refresh(&user)

	return user
}

type slackBody struct {
	Text   string           `json:"text"`
	Blocks []map[string]any `json:"blocks"`
}

func TestAUserSavesAWebhookWhichIsStoredEncryptedAndNeverSentBack(t *testing.T) {
	client := tests.New(t)
	user := client.Create(factories.User)

	client.ActingAs(&user).PutJSON("/api/slack", map[string]any{"webhook_url": webhook}).
		AssertOK().AssertExactJSON(map[string]any{"slackConnected": true})

	client.AssertDatabaseMissing("users", map[string]any{"slack_webhook_url": webhook})
	client.Refresh(&user)
	if user.SlackWebhookURL == nil || user.SlackWebhookURL.Value != webhook {
		t.Fatalf("the webhook did not load back: %v", user.SlackWebhookURL)
	}
	client.ActingAs(&user).Get("/").AssertInertia("Dashboard").
		AssertProp("auth.user.slackConnected", true).AssertDontSee("hooks.slack.com")
}

func TestOnlySlackWebhookURLsAreAccepted(t *testing.T) {
	for name, url := range map[string]string{
		"another host":     "https://example.com/services/T000/B000/x",
		"a local address":  "http://127.0.0.1:8000/api/bookmarks",
		"plain http":       "http://hooks.slack.com/services/T000/B000/x",
		"a lookalike host": "https://hooks.slack.com.evil.test/services/x",
		"not a url":        "hooks.slack.com/services/x",
	} {
		t.Run(name, func(t *testing.T) {
			// A client per subtest: a client reports failures on the test that made it.
			client := tests.New(t)
			user := client.Create(factories.User)
			client.ActingAs(&user).PutJSON("/api/slack", map[string]any{"webhook_url": url}).
				AssertUnprocessable().AssertInvalid("webhook_url")
		})
	}
}

func TestDisconnectingForgetsTheWebhook(t *testing.T) {
	client := tests.New(t)
	user := slackUser(t, client)

	client.ActingAs(&user).DeleteJSON("/api/slack").AssertOK().AssertExactJSON(map[string]any{"slackConnected": false})

	client.Refresh(&user)
	if user.SlackWebhookURL != nil {
		t.Fatal("the webhook is still saved")
	}
}

func TestTheTestMessageIsPostedToTheUsersWebhookRightAway(t *testing.T) {
	client := tests.New(t)
	slack := httpclienttest.New(client)
	user := slackUser(t, client)

	client.ActingAs(&user).PostJSON("/api/slack/test", nil).AssertNoContent()

	slack.AssertSentCount(1)
	slack.AssertSent(func(req *httpclienttest.Request) bool {
		body, err := req.JSON[slackBody]()
		return err == nil && req.URL == webhook && body.Text == "Markly가 이 채널에 연결됐어요"
	})
}

func TestAWebhookSlackRefusesGivesA422WithAMessage(t *testing.T) {
	client := tests.New(t)
	httpclienttest.New(client).Respond("hooks.slack.com/*", httpclienttest.Text("no_service").WithStatus(404))
	user := slackUser(t, client)

	client.ActingAs(&user).PostJSON("/api/slack/test", nil).
		AssertUnprocessable().AssertJSONPath("message", "Slack이 메시지를 받지 않았어요. webhook URL을 확인해주세요.")
}

func TestTheTestMessageNeedsASavedWebhook(t *testing.T) {
	client := tests.New(t)
	slack := httpclienttest.New(client)
	user := client.Create(factories.User)

	client.ActingAs(&user).PostJSON("/api/slack/test", nil).AssertConflict()

	slack.AssertNothingSent()
}

func TestTheSlackRoutesNeedASignedInUser(t *testing.T) {
	client := tests.New(t)

	client.PutJSON("/api/slack", map[string]any{"webhook_url": webhook}).AssertUnauthorized()
	client.PostJSON("/api/slack/test", nil).AssertUnauthorized()
}

func TestTheDigestGoesToSlackOnlyOnceAWebhookIsSaved(t *testing.T) {
	client := tests.New(t)
	slack := httpclienttest.New(client)
	without := client.Create(factories.User)
	with := slackUser(t, client)
	digest := notifications.WeeklyDigest{Bookmarks: []models.Bookmark{{Title: "Queues", URL: "https://laravel.com/docs/queues"}}, Total: 1}

	if err := notification.Send(client.Context(), digest, &without, &with); err != nil {
		t.Fatal(err)
	}

	slack.AssertSentCount(1)
	slack.AssertSent(func(req *httpclienttest.Request) bool { return req.URL == webhook })
}

func TestTheSlackDigestLinksTheBookmarksAndEscapesWhatUsersWrote(t *testing.T) {
	client := tests.New(t)
	slack := httpclienttest.New(client)
	user := slackUser(t, client)
	summary := "a > b"
	digest := notifications.WeeklyDigest{Bookmarks: []models.Bookmark{{
		Title: "Tips <!channel> & tricks", URL: "https://example.com/a?b=1&c=2|x", Summary: &summary,
	}}, Total: 1}

	if err := notification.Send(client.Context(), digest, &user); err != nil {
		t.Fatal(err)
	}

	body, err := slack.Sent()[0].JSON[slackBody]()
	if err != nil {
		t.Fatal(err)
	}
	header, _ := json.Marshal(body.Blocks[0])
	section := body.Blocks[1]["text"].(map[string]any)["text"]
	want := "*<https://example.com/a?b=1&c=2%7Cx|Tips &lt;!channel&gt; &amp; tricks>*\na &gt; b"
	if !strings.Contains(string(header), "이번 주에 저장한 북마크 1개") || section != want {
		t.Fatalf("header %s\nsection %q\nwant    %q", header, section, want)
	}
	if button, _ := json.Marshal(body.Blocks[2]); !strings.Contains(string(button), `"Markly 열기"`) {
		t.Fatalf("no button: %s", button)
	}
}

func TestTheSlackDigestShowsTenBookmarksAndCountsTheRest(t *testing.T) {
	client := tests.New(t)
	slack := httpclienttest.New(client)
	user := slackUser(t, client)
	bookmarks := make([]models.Bookmark, notifications.DigestShown)
	for i := range bookmarks {
		bookmarks[i] = models.Bookmark{Title: "Post", URL: "https://example.com"}
	}

	if err := notification.Send(client.Context(), notifications.WeeklyDigest{Bookmarks: bookmarks, Total: 12}, &user); err != nil {
		t.Fatal(err)
	}

	body, _ := slack.Sent()[0].JSON[slackBody]()
	sections, context := 0, ""
	for _, b := range body.Blocks {
		switch b["type"] {
		case "section":
			sections++
		case "context":
			context = b["elements"].([]any)[0].(map[string]any)["text"].(string)
		}
	}
	if sections != 10 || context != "외 2개는 Markly에서 볼 수 있어요." {
		t.Fatalf("%d sections, context %q", sections, context)
	}
}
