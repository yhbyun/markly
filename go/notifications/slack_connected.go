package notifications

import (
	"context"

	"go.laravel.com/notification"
	"go.laravel.com/slack"

	"app/models"
)

// SlackConnected is the test message from the Slack dialog, sent right away so the dialog can show
// what Slack said.
type SlackConnected struct{}

func (SlackConnected) Messages(ctx context.Context, user *models.User) (notification.Messages, error) {
	return notification.Messages{
		Channels: []any{slack.Message{
			Text: "Markly가 이 채널에 연결됐어요",
			Blocks: []slack.Block{
				slack.Section{Text: "월요일 아침마다 지난주에 저장한 북마크를 여기로 보내드려요."},
			},
		}},
	}, nil
}
