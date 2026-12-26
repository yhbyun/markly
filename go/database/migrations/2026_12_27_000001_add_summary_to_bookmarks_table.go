package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func addSummaryToBookmarksTable(ctx context.Context) error {
	return schema.Alter(ctx, "bookmarks", func(table *schema.Blueprint) {
		table.Text("summary").Nullable()
		table.Timestamp("summarized_at").Nullable()
	})
}
