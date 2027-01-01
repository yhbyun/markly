// Package slackhooks is the Slack dialog: paste an incoming webhook, send a test message, or
// disconnect.
package slackhooks

import (
	"log/slog"
	"net/http"

	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/notification"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"app/models"
	"app/notifications"
	"app/services"
)

type Webhook struct {
	URL string `json:"webhook_url"`
}

// Rules takes the request for the allowed prefix. Only Slack's own host: the server posts to this
// URL, so any other host would let a user point Markly at an address inside the network.
func (f *Webhook) Rules(r *web.Request) (validation.Rules, error) {
	prefix := services.From(r).SlackWebhookPrefix
	invalid := prefix + " 로 시작하는 Slack webhook URL을 넣어주세요."

	return validation.For(f, rule.Field(&f.URL,
		rule.Required,
		rule.Max(255),
		rule.URL.Message(invalid),
		rule.StartsWith(prefix).Message(invalid),
	)), nil
}

func Update(r *web.Request) *web.Response {
	form, err := r.Validate[Webhook]()
	if err != nil {
		return web.Fail(err)
	}
	// A plain string: the Encrypted field encrypts whatever an update writes to its column.
	if err := model.Update(r, models.CurrentUser(r), db.Values{"slack_webhook_url": form.URL}); err != nil {
		return web.Fail(err)
	}

	return web.JSON(map[string]bool{"slackConnected": true})
}

func Destroy(r *web.Request) *web.Response {
	if err := model.Update(r, models.CurrentUser(r), db.Values{"slack_webhook_url": nil}); err != nil {
		return web.Fail(err)
	}

	return web.JSON(map[string]bool{"slackConnected": false})
}

// Test sends now, not on the queue, so the dialog can say whether Slack took the message.
func Test(r *web.Request) *web.Response {
	user := models.CurrentUser(r)
	if user.SlackWebhookURL == nil {
		return web.JSON(map[string]string{"message": "먼저 Slack webhook URL을 저장해주세요."}).WithStatus(http.StatusConflict)
	}

	if err := notification.Send(r, notifications.SlackConnected{}, user); err != nil {
		slog.WarnContext(r, "Slack test message failed", "user", user.ID, "error", err)
		// 422, not 502: the URL the user saved is what's wrong, and the dialog shows 4xx messages.
		return web.JSON(map[string]string{"message": "Slack이 메시지를 받지 않았어요. webhook URL을 확인해주세요."}).
			WithStatus(http.StatusUnprocessableEntity)
	}

	return web.NoContent()
}
