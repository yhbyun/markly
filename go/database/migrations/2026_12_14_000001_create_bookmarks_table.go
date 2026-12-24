package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func createBookmarksTable(ctx context.Context) error {
	err := schema.Create(ctx, "bookmarks", func(table *schema.Blueprint) {
		table.ID()
		table.ForeignID("user_id").Constrained().CascadeOnDelete()
		table.Text("url")
		table.String("title")
		table.Text("description").Nullable()
		table.Text("favicon_url").Nullable()
		// Screenshot state: none (not requested), pending, ready, failed...
		table.String("thumbnail_status").Default("none").Index()
		table.String("thumbnail_path").Nullable()
		table.Boolean("is_favorite").Default(false)
		table.Boolean("is_public").Default(false)
		table.String("share_token").Nullable().Unique()
		table.Timestamps()

		table.Index("user_id", "created_at", "id")
	})
	if err != nil {
		return err
	}

	err = schema.Create(ctx, "tags", func(table *schema.Blueprint) {
		table.ID()
		table.ForeignID("user_id").Constrained().CascadeOnDelete()
		table.String("name")

		table.Unique("user_id", "name")
	})
	if err != nil {
		return err
	}

	return schema.Create(ctx, "bookmark_tag", func(table *schema.Blueprint) {
		table.ForeignID("bookmark_id").Constrained().CascadeOnDelete()
		table.ForeignID("tag_id").Constrained().CascadeOnDelete()

		table.Unique("bookmark_id", "tag_id")
		table.Index("tag_id")
	})
}
