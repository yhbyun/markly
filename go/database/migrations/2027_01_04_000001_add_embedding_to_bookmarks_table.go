package migrations

import (
	"context"

	"go.laravel.com/db"
	"go.laravel.com/schema"
)

// Laravel stores each bookmark's embedding here when the search engine is the database. Only
// PostgreSQL and MariaDB have a vector column and can search by it; SQLite keeps the text, so a
// sync still works there, and searches stay text searches.
func addEmbeddingToBookmarksTable(ctx context.Context) error {
	return schema.Alter(ctx, "bookmarks", func(table *schema.Blueprint) {
		switch db.From(ctx).Dialect() {
		case db.Postgres, db.MariaDB:
			table.Vector("embedding", 768).Nullable()
		default:
			table.Text("embedding").Nullable()
		}
	})
}
