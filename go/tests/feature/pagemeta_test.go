package feature_test

import (
	"testing"

	"go.laravel.com/httpclienttest"
	"golang.org/x/text/encoding/korean"
)

func TestItReadsAPageAndDecodesItsCharset(t *testing.T) {
	client, _ := actingUser(t)
	euckr, _ := korean.EUCKR.NewEncoder().String(`<title>한글 제목</title><meta name="description" content="설명">`)
	httpclienttest.New(client).Respond("example.com/*",
		httpclienttest.Text(euckr).WithHeader("Content-Type", "text/html; charset=euc-kr"))

	client.PostJSON("/api/meta", map[string]string{"url": "https://example.com/post"}).
		AssertOK().
		AssertExactJSON(map[string]any{
			"url":          "https://example.com/post",
			"title":        "한글 제목",
			"description":  "설명",
			"thumbnailUrl": nil,
			"faviconUrl":   "https://example.com/favicon.ico",
		})
}

func TestRedirectsAreFollowedAndEachHopIsChecked(t *testing.T) {
	client, _ := actingUser(t)
	httpclienttest.New(client).
		Respond("example.com/start", httpclienttest.Status(302).WithHeader("Location", "/final")).
		Respond("example.com/final", httpclienttest.Text("<title>Final</title>").WithHeader("Content-Type", "text/html")).
		Respond("example.com/evil", httpclienttest.Status(301).WithHeader("Location", "http://169.254.169.254/latest/meta-data/"))

	client.PostJSON("/api/meta", map[string]string{"url": "https://example.com/start"}).
		AssertJSON(map[string]any{"url": "https://example.com/final", "title": "Final"})
	client.PostJSON("/api/meta", map[string]string{"url": "https://example.com/evil"}).
		AssertBadRequest().
		AssertJSON(map[string]any{"message": "허용되지 않는 URL입니다"})
}

func TestTooManyRedirectsAndErrorStatusesFail(t *testing.T) {
	client, _ := actingUser(t)
	httpclienttest.New(client).
		Respond("example.com/loop", httpclienttest.Status(302).WithHeader("Location", "/loop")).
		Respond("example.com/gone", httpclienttest.Status(404))

	for _, path := range []string{"loop", "gone"} {
		client.PostJSON("/api/meta", map[string]string{"url": "https://example.com/" + path}).
			AssertBadRequest().
			AssertJSON(map[string]any{"message": "페이지 정보를 가져오지 못했습니다"})
	}
}

func TestInternalURLsAreRefusedBeforeAnyRequest(t *testing.T) {
	client, _ := actingUser(t)
	fake := httpclienttest.New(client)

	client.PostJSON("/api/meta", map[string]string{"url": "http://127.0.0.1/admin"}).
		AssertBadRequest().
		AssertJSON(map[string]any{"message": "허용되지 않는 URL입니다"})
	fake.AssertNothingSent()
}

func TestABookmarkWithoutATitleTakesItFromThePage(t *testing.T) {
	client, _ := actingUser(t)
	httpclienttest.New(client).Respond("example.com/*", httpclienttest.Text(
		`<title>From the page</title><meta name="description" content="Page text"><link rel="icon" href="/i.png">`,
	).WithHeader("Content-Type", "text/html"))

	client.PostJSON("/api/bookmarks", map[string]any{"url": "https://example.com/a", "description": nil}).
		AssertCreated().
		AssertJSON(map[string]any{
			"title":       "From the page",
			"description": nil,
			"faviconUrl":  "https://example.com/i.png",
		})
}

func TestAPageThatCannotBeReadStillSavesTheBookmark(t *testing.T) {
	client, _ := actingUser(t)
	httpclienttest.New(client).Respond("example.com/*", httpclienttest.Status(500))

	client.PostJSON("/api/bookmarks", map[string]any{"url": "https://example.com/down"}).
		AssertCreated().
		AssertJSONPath("title", "https://example.com/down")
}
