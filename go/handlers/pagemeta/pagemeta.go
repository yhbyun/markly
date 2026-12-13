package pagemeta

import (
	"errors"
	"net/http"

	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"app/services"
	"app/support/fetch"
	"app/support/pagemeta"
)

type PageURL struct {
	URL string `json:"url"`
}

func (f *PageURL) Rules() validation.Rules {
	return validation.For(f, rule.Field(&f.URL,
		rule.Required.Message("http(s) URL을 입력해주세요"),
		rule.Max(2048).Message("http(s) URL을 입력해주세요"),
		rule.URLSchemes("http", "https").Message("http(s) URL을 입력해주세요"),
	))
}

// Store reads a page for the bookmark form, which calls it when the user pastes a URL...
func Store(r *web.Request) *web.Response {
	form, err := r.Validate[PageURL]()
	if err != nil {
		return web.Fail(err)
	}

	meta, err := pagemeta.Read(r, services.From(r).Fetcher, form.URL)
	switch {
	case errors.Is(err, fetch.ErrBlocked):
		return web.Abortf(http.StatusBadRequest, "허용되지 않는 URL입니다")
	case err != nil:
		return web.Abortf(http.StatusBadRequest, "페이지 정보를 가져오지 못했습니다")
	}

	return web.JSON(meta)
}
