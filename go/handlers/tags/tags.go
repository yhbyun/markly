package tags

import (
	"slices"

	"go.laravel.com/model"
	"go.laravel.com/web"

	"app/models"
)

type TagCount struct {
	Name  string `json:"name"`
	Count int    `json:"count"`
}

// Index lists the user's tags with how many bookmarks use each, most used first...
func Index(r *web.Request) *web.Response {
	tags, err := model.Query[models.Tag]().
		Where("user_id", "=", models.CurrentUser(r).ID).
		WithCount("bookmarks").
		OrderBy("name").
		Get(r)
	if err != nil {
		return web.Fail(err)
	}

	counts := make([]TagCount, 0, len(tags))
	for _, tag := range tags {
		counts = append(counts, TagCount{Name: tag.Name, Count: *tag.BookmarksCount})
	}
	// The count isn't a model column, so the query can't order by it; one user's tags fit in memory...
	slices.SortStableFunc(counts, func(a, b TagCount) int { return b.Count - a.Count })

	return web.JSON(counts)
}
