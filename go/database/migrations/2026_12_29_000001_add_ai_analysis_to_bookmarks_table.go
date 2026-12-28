package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func addAIAnalysisToBookmarksTable(ctx context.Context) error {
	return schema.Alter(ctx, "bookmarks", func(table *schema.Blueprint) {
		// none | pending | ready | failed, like thumbnail_status.
		table.String("ai_status").Default("none")
		table.JSON("suggested_tags").Nullable()
	})
}
