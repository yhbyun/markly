package migrations

import (
	"context"

	"go.laravel.com/schema"
)

// The model encrypts the URL: the URL alone lets anyone post to the user's channel.
func addSlackWebhookURLToUsersTable(ctx context.Context) error {
	return schema.Alter(ctx, "users", func(table *schema.Blueprint) {
		table.Text("slack_webhook_url").Nullable()
	})
}
