package summaries

import (
	"errors"
	"log/slog"
	"net/http"
	"strings"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/web"

	"app/agents"
	"app/models"
	"app/services"
	"app/support/fetch"
	"app/support/pagetext"
)

// Store reads the page again, asks the model for a short summary and stores it on the bookmark.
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
		return web.Abortf(http.StatusUnprocessableEntity, "요약할 본문이 없는 페이지입니다")
	}

	res, err := agents.BookmarkSummarizer.Prompt(agents.SummaryPrompt(bookmark.Title, text)).Run(r)
	if err != nil {
		slog.ErrorContext(r, "summary failed", "bookmark", bookmark.ID, "error", err)
		return web.Abortf(http.StatusBadGateway, "AI 요약을 만들지 못했습니다. 잠시 후 다시 시도해주세요")
	}

	if err := model.Update(r, &bookmark, db.Values{
		"summary":       strings.TrimSpace(res.Text),
		"summarized_at": time.Now(),
	}); err != nil {
		return web.Fail(err)
	}

	loaded, err := model.Query[models.Bookmark]().With("tags").Find(r, bookmark.ID)
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(loaded.Resource())
}
