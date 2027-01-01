// Package notifications holds the messages Markly sends to its users.
package notifications

import (
	"context"
	"fmt"

	"go.laravel.com/mail"
	"go.laravel.com/notification"
	"go.laravel.com/slack"
	"go.laravel.com/str"
	"go.laravel.com/urls"

	"app/models"
)

// DigestShown is how many bookmarks the mail lists; it counts the rest.
const DigestShown = 10

// WeeklyDigest is the bookmarks a user saved in the last week, by mail, and to Slack when the user
// saved a webhook. Queue renders both messages when it queues them, so the command loads each
// user's bookmarks and hands them over here.
type WeeklyDigest struct {
	// Bookmarks are the newest ones, at most DigestShown.
	Bookmarks []models.Bookmark
	// Total counts every bookmark saved in the week.
	Total int
}

func (n WeeklyDigest) Messages(ctx context.Context, user *models.User) (notification.Messages, error) {
	unsubscribe, err := UnsubscribeURL(ctx, user)
	if err != nil {
		return notification.Messages{}, err
	}

	type item struct{ Title, URL, Summary string }
	items := make([]item, 0, len(n.Bookmarks))
	for _, b := range n.Bookmarks {
		it := item{Title: b.Title, URL: b.URL}
		if b.Summary != nil {
			it.Summary = str.Limit(*b.Summary, 140)
		}
		items = append(items, it)
	}

	subject := fmt.Sprintf("이번 주에 저장한 북마크 %d개", n.Total)
	more := n.Total - len(n.Bookmarks)

	// A user without a webhook has the zero SlackRoute, and the Slack message is skipped.
	blocks := []slack.Block{slack.Header{Text: subject}}
	for _, it := range items {
		// Title and summary are strings a user wrote: Markdownf escapes them, and Go won't let a
		// string variable into a Markdown field without it.
		text := slack.Markdownf("*%s*", slack.Link(it.URL, str.Limit(it.Title, 150)))
		if it.Summary != "" {
			text = slack.Markdownf("%s\n%s", text, it.Summary)
		}
		blocks = append(blocks, slack.Section{Text: text})
	}
	if more > 0 {
		blocks = append(blocks, slack.Context{Elements: []slack.ContextElement{
			slack.Markdownf("외 %d개는 Markly에서 볼 수 있어요.", more),
		}})
	}
	blocks = append(blocks, slack.Actions{Elements: []slack.Element{
		slack.Button{Label: "Markly 열기", URL: urls.To(ctx, "/"), Style: slack.Primary},
	}})

	return notification.Messages{
		Mail: mail.Message{
			Subject: subject,
			View:    "mails.weekly-digest",
			Data: map[string]any{
				"Bookmarks":   items,
				"More":        more,
				"Unsubscribe": unsubscribe,
			},
		},
		Channels: []any{slack.Message{Text: slack.Markdownf("%s", subject), Blocks: blocks}},
	}, nil
}

// UnsubscribeURL is a link that works without signing in, for as long as APP_KEY stays the same.
func UnsubscribeURL(ctx context.Context, user *models.User) (string, error) {
	return urls.SignedRoute(ctx, "digest.unsubscribe", user.ID)
}
