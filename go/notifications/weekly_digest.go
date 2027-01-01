// Package notifications holds the messages Markly sends to its users.
package notifications

import (
	"context"
	"fmt"

	"go.laravel.com/mail"
	"go.laravel.com/notification"
	"go.laravel.com/str"
	"go.laravel.com/urls"

	"app/models"
)

// DigestShown is how many bookmarks the mail lists; it counts the rest.
const DigestShown = 10

// WeeklyDigest is the bookmarks a user saved in the last week, by mail. Queue renders the mail
// when it queues it, so the command loads each user's bookmarks and hands them over here.
type WeeklyDigest struct {
	// Bookmarks are the newest ones, at most DigestShown.
	Bookmarks []models.Bookmark
	// Total counts every bookmark saved in the week.
	Total int
}

func (n WeeklyDigest) Messages(ctx context.Context, user *models.User) (notification.Messages, error) {
	unsubscribe, err := UnsubscribeURL(ctx, user)
	if err != nil {
		type item struct{ Title, URL, Summary string }
		items := make([]item, 0, len(n.Bookmarks))
		for _, b := range n.Bookmarks {
			it := item{Title: b.Title, URL: b.URL}
			if b.Summary != nil {
				it.Summary = str.Limit(*b.Summary, 140)
			}
			items = append(items, it)
		}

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

	return notification.Messages{
		Mail: mail.Message{
			Subject: fmt.Sprintf("이번 주에 저장한 북마크 %d개", n.Total),
			View:    "mails.weekly-digest",
			Data: map[string]any{
				"Bookmarks":   items,
				"More":        n.Total - len(n.Bookmarks),
				"Unsubscribe": unsubscribe,
			},
		},
	}, nil
}

// UnsubscribeURL is a link that works without signing in, for as long as APP_KEY stays the same.
func UnsubscribeURL(ctx context.Context, user *models.User) (string, error) {
	return urls.SignedRoute(ctx, "digest.unsubscribe", user.ID)
}
