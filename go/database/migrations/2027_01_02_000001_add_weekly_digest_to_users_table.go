package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func addWeeklyDigestToUsersTable(ctx context.Context) error {
	return schema.Alter(ctx, "users", func(table *schema.Blueprint) {
		table.Boolean("weekly_digest").Default(true)
	})
}
