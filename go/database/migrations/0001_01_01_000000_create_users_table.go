package migrations

import (
	"context"

	"go.laravel.com/schema"
	"go.laravel.com/session"
)

func createUsersTable(ctx context.Context) error {
	err := schema.Create(ctx, "users", func(table *schema.Blueprint) {
		table.ID()
		table.String("name").Nullable()
		table.String("email").Unique()
		table.Timestamp("email_verified_at").Nullable()
		// Null for accounts that only sign in with Google...
		table.String("password").Nullable()
		table.String("avatar_url").Nullable()
		table.String("google_id").Nullable().Unique()
		table.RememberToken()
		table.Timestamps()
	})
	if err != nil {
		return err
	}

	return session.CreateTable(ctx)
}
