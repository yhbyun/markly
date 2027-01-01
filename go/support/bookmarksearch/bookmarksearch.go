// Package bookmarksearch builds the search box's and the assistant's search of one user's
// bookmarks, by meaning and by words.
package bookmarksearch

import (
	"context"
	"log/slog"
	"strings"

	"go.laravel.com/config"
	"go.laravel.com/model"
	"go.laravel.com/search"

	"app/models"
)

// MinScore is the least ranking score a hybrid match needs. Every bookmark is a little similar
// to any query, so without it a search for nonsense lists them all; 0.7 drops typo matches.
const MinScore = 0.65

// Query is the search of user's bookmarks for q, with the favorite and tag filters. The index
// holds no tags, so the tag's bookmarks come from the database.
func Query(ctx context.Context, userID int64, q, tag string, favorite bool) (*search.Builder[models.Bookmark], error) {
	query := search.Query[models.Bookmark](q).
		WhereEq("user_id", userID).
		WhereEqIf(favorite, "is_favorite", true)

	if tag := strings.ToLower(strings.TrimSpace(tag)); tag != "" {
		ids, err := model.Query[models.Bookmark]().
			Where("user_id", "=", userID).
			HasWhere("tags", func(q *model.Builder[models.Tag]) *model.Builder[models.Tag] {
				return q.Where("name", "=", tag)
			}).
			Pluck[int64](ctx, "id")
		if err != nil {
			return nil, err
		}
		query = query.WhereIn("id", ids)
	}

	return query, nil
}

// Run runs the search by meaning and by words when the engine keeps an index, and by words
// alone otherwise. The database engine can't compare embeddings on SQLite. When the hybrid search
// fails, for example because Ollama is down and the query can't be embedded, it logs why and
// searches by words.
func Run[R any](ctx context.Context, query *search.Builder[models.Bookmark], run func(*search.Builder[models.Bookmark]) (R, error)) (R, error) {
	if engine := config.From(ctx).Search.Engine; engine == "database" || engine == "discard" {
		return run(query)
	}
	result, err := run(query.Hybrid().MinSimilarity(MinScore))
	if err == nil {
		return result, nil
	}
	slog.WarnContext(ctx, "hybrid search failed, searching by words", "error", err)

	return run(query)
}
