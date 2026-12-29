// Package asks answers questions from the signed-in user's own bookmarks.
package asks

import (
	"log/slog"
	"net/http"
	"regexp"
	"slices"
	"strconv"
	"strings"

	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"app/agents"
	"app/models"
)

type Question struct {
	Question string `json:"question"`
}

func (f *Question) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Question, rule.Required, rule.Max(500)),
	)
}

// Source is a bookmark the answer cites.
type Source struct {
	ID    int64  `json:"id"`
	Title string `json:"title"`
	URL   string `json:"url"`
}

// Store answers a question. The tools read the user from the request context, so they only
// ever see this user's bookmarks.
func Store(r *web.Request) *web.Response {
	form, err := r.Validate[Question]()
	if err != nil {
		return web.Fail(err)
	}

	res, err := agents.BookmarkAssistant.Prompt(form.Question).Run(r)
	if err != nil {
		slog.ErrorContext(r, "ask failed", "error", err)
		return web.Abortf(http.StatusBadGateway, "AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요")
	}

	answer := strings.TrimSpace(res.Text)
	if answer == "" {
		// The model can end on a tool call or an empty turn; there is nothing to show.
		slog.WarnContext(r, "ask got an empty answer", "steps", len(res.Steps))
		return web.Abortf(http.StatusBadGateway, "AI가 답을 마무리하지 못했습니다. 질문을 바꿔 다시 시도해주세요")
	}
	sources, err := Sources(r, models.CurrentUser(r).ID, answer)
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(map[string]any{"answer": answer, "sources": sources})
}

var citation = regexp.MustCompile(`\[#(\d+)\]`)

// Sources returns the bookmarks the answer cites as [#id], in the order it cites them. Ids are
// looked up among the user's own bookmarks again, so an id the model made up turns into nothing.
func Sources(r *web.Request, userID int64, answer string) ([]Source, error) {
	var ids []int64
	for _, m := range citation.FindAllStringSubmatch(answer, -1) {
		id, err := strconv.ParseInt(m[1], 10, 64)
		if err == nil && !slices.Contains(ids, id) {
			ids = append(ids, id)
		}
	}
	sources := []Source{}
	if len(ids) == 0 {
		return sources, nil
	}

	found, err := model.Query[models.Bookmark]().Where("user_id", "=", userID).WhereIn("id", ids).Get(r)
	if err != nil {
		return nil, err
	}
	for _, id := range ids {
		if i := slices.IndexFunc(found, func(b models.Bookmark) bool { return b.ID == id }); i >= 0 {
			sources = append(sources, Source{ID: id, Title: found[i].Title, URL: found[i].URL})
		}
	}
	return sources, nil
}
