package migrations

import (
	"context"

	"go.laravel.com/schema"
)

// createAIUsagesTable keeps one row per model run: a question or one half of a page analysis.
func createAIUsagesTable(ctx context.Context) error {
	return schema.Create(ctx, "ai_usages", func(table *schema.Blueprint) {
		table.ID()
		table.ForeignID("user_id").Constrained().CascadeOnDelete()
		table.String("feature")
		table.String("model").Nullable()
		table.Integer("input_tokens").Unsigned()
		table.Integer("output_tokens").Unsigned()
		table.Timestamp("created_at").UseCurrent()

		table.Index("user_id", "created_at")
	})
}
