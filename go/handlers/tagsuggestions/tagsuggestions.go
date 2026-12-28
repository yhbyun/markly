// Package tagsuggestions asks the model for tags for one bookmark.
package tagsuggestions

import (
	"errors"
	"log/slog"
	"net/http"
	"slices"
	"strings"
	"unicode/utf8"

	"go.laravel.com/auth"
	"go.laravel.com/model"
	"go.laravel.com/web"

	"app/agents"
	"app/models"
	"app/services"
	"app/support/fetch"
	"app/support/pagetext"
)

const (
	// maxSuggestions is how many suggestions reach the card, whatever the model returns.
	maxSuggestions = 3
	// existingInPrompt is how many of the user's most used tags go into the prompt.
	existingInPrompt = 50
)

// Suggestion is one suggested tag; Existing is true when the user already has a tag of that name.
type Suggestion struct {
	Name     string `json:"name"`
	Existing bool   `json:"existing"`
}

// Store reads the page again and asks the model for tags. Nothing is saved: the user picks from the suggestions.
func Store(r *web.Request) *web.Response {
	bookmark, err := model.FromRoute[models.Bookmark](r, "bookmark")
	if err != nil {
		return web.Fail(err)
	}
	if err := auth.Authorize(r, models.ManageBookmark(&bookmark)); err != nil {
		return web.Fail(err)
	}

	text, err := pagetext.Read(r, services.From(r).Fetcher, bookmark.URL)
	switch {
	case errors.Is(err, fetch.ErrBlocked):
		return web.Abortf(http.StatusBadRequest, "허용되지 않는 URL입니다")
	case err != nil:
		return web.Abortf(http.StatusBadRequest, "페이지를 가져오지 못했습니다")
	case text == "":
		return web.Abortf(http.StatusUnprocessableEntity, "태그를 추천할 본문이 없는 페이지입니다")
	}

	userTags, err := model.Query[models.Tag]().
		Where("user_id", "=", bookmark.UserID).
		WithCount("bookmarks").
		OrderByCountDesc("bookmarks").
		OrderBy("name").
		Limit(existingInPrompt).
		Get(r)
	if err != nil {
		return web.Fail(err)
	}
	existing := make([]string, 0, len(userTags))
	for _, tag := range userTags {
		existing = append(existing, tag.Name)
	}
	withTags, err := model.Query[models.Bookmark]().With("tags").Find(r, bookmark.ID)
	if err != nil {
		return web.Fail(err)
	}
	current := make([]string, 0, len(withTags.Tags))
	for _, tag := range withTags.Tags {
		current = append(current, tag.Name)
	}

	res, err := agents.TagSuggester.Prompt(agents.TagPrompt(bookmark.Title, text, existing, current)).Run(r)
	if err != nil {
		slog.ErrorContext(r, "tag suggestion failed", "bookmark", bookmark.ID, "error", err)
		return web.Abortf(http.StatusBadGateway, "AI 태그 추천을 만들지 못했습니다. 잠시 후 다시 시도해주세요")
	}

	// The output passed the schema, but it is still model output: normalize it the way the bookmark
	// form does, drop tags the bookmark has or the form would reject, and cap the count.
	names := []string{}
	for _, tag := range res.Output.Tags {
		name := strings.ToLower(strings.TrimSpace(tag))
		if name == "" || utf8.RuneCountInString(name) > 30 || slices.Contains(current, name) || slices.Contains(names, name) {
			continue
		}
		names = append(names, name)
		if len(names) == maxSuggestions {
			break
		}
	}

	suggestions := []Suggestion{}
	if len(names) > 0 {
		// Checked against all of the user's tags, not only the ones that were in the prompt.
		known, err := model.Query[models.Tag]().
			Where("user_id", "=", bookmark.UserID).
			WhereIn("name", names).
			Pluck[string](r, "name")
		if err != nil {
			return web.Fail(err)
		}
		for _, name := range names {
			suggestions = append(suggestions, Suggestion{Name: name, Existing: slices.Contains(known, name)})
		}
	}

	return web.JSON(map[string]any{"suggestions": suggestions})
}
