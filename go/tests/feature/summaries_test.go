package feature_test

import (
	"fmt"
	"strings"
	"testing"
	"time"

	"go.laravel.com/aitest"
	"go.laravel.com/httpclienttest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/queuetest"

	"app/agents"
	"app/database/factories"
	"app/models"
)

func summaryBookmark(t *testing.T) (*laraveltest.Client, models.Bookmark, string) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) {
		b.URL = "https://example.com/post"
		b.Title = "Octane 소개"
	})

	return client, bookmark, fmt.Sprintf("/api/bookmarks/%d/summary", bookmark.ID)
}

func TestThePageTextIsSummarizedAndStored(t *testing.T) {
	client, bookmark, path := summaryBookmark(t)
	httpclienttest.New(client).Respond("example.com/*",
		httpclienttest.Text("<main><p>Octane keeps the app in memory.</p><script>steal()</script></main>").
			WithHeader("Content-Type", "text/html"))
	fake := aitest.ForAgent(aitest.New(client), agents.BookmarkSummarizer,
		aitest.Text("Octane은 앱을 메모리에 올려 두고 요청을 처리한다."))

	client.PostJSON(path, map[string]any{}).
		AssertOK().
		AssertJSON(map[string]any{"summary": "Octane은 앱을 메모리에 올려 두고 요청을 처리한다."})

	fake.AssertPrompted(func(r aitest.RecordedRequest) bool {
		text := r.LastUserText()
		return strings.Contains(text, "Title: Octane 소개") &&
			strings.Contains(text, "<page>\nOctane keeps the app in memory.\n</page>") &&
			!strings.Contains(text, "steal()")
	})

	stored, err := model.Query[models.Bookmark]().Find(client.Context(), bookmark.ID)
	if err != nil {
		t.Fatal(err)
	}
	if stored.Summary == nil || *stored.Summary != "Octane은 앱을 메모리에 올려 두고 요청을 처리한다." || stored.SummarizedAt == nil {
		t.Fatalf("summary not stored: %v %v", stored.Summary, stored.SummarizedAt)
	}
}

func TestAnotherUsersBookmarkIsNotFound(t *testing.T) {
	owner, _, path := summaryBookmark(t)
	stranger := owner.Create(factories.User)
	client := owner.ActingAs(&stranger)
	fake := aitest.New(client)

	client.PostJSON(path, map[string]any{}).AssertNotFound()

	fake.AssertNothingPrompted()
}

func TestAPageWithoutTextIsNotSentToTheModel(t *testing.T) {
	client, _, path := summaryBookmark(t)
	httpclienttest.New(client).Respond("example.com/*",
		httpclienttest.Text("<body><script>x()</script></body>").WithHeader("Content-Type", "text/html"))
	fake := aitest.New(client)

	client.PostJSON(path, map[string]any{}).
		AssertUnprocessable().
		AssertJSON(map[string]any{"message": "요약할 본문이 없는 페이지입니다"})

	fake.AssertNothingPrompted()
}

func TestAPageThatCannotBeFetchedIsA400(t *testing.T) {
	client, _, path := summaryBookmark(t)
	httpclienttest.New(client).Respond("example.com/*", httpclienttest.Status(404))
	fake := aitest.New(client)

	client.PostJSON(path, map[string]any{}).
		AssertBadRequest().
		AssertJSON(map[string]any{"message": "페이지를 가져오지 못했습니다"})

	fake.AssertNothingPrompted()
}

func TestABookmarkPointingAtAnInternalAddressIsRefused(t *testing.T) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) {
		b.URL = "http://169.254.169.254/latest/meta-data/"
	})
	fake := aitest.New(client)

	client.PostJSON(fmt.Sprintf("/api/bookmarks/%d/summary", bookmark.ID), map[string]any{}).
		AssertBadRequest().
		AssertJSON(map[string]any{"message": "허용되지 않는 URL입니다"})

	fake.AssertNothingPrompted()
}

func TestChangingTheURLClearsTheOldSummary(t *testing.T) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) {
		b.URL = "https://example.com/post"
		b.Summary = new("예전 요약")
		b.SummarizedAt = new(time.Now())
	})

	client.PatchJSON(fmt.Sprintf("/api/bookmarks/%d", bookmark.ID), map[string]any{"url": "https://example.org/other"}).
		AssertOK().
		AssertJSON(map[string]any{"summary": nil, "summarizedAt": nil})
}

func TestSummariesAreRateLimitedPerUser(t *testing.T) {
	client, _, path := summaryBookmark(t)
	httpclienttest.New(client).Respond("example.com/*",
		httpclienttest.Text("<p>Text</p>").WithHeader("Content-Type", "text/html"))
	aitest.New(client).Respond(aitest.Text("요약"))

	for range 10 {
		client.PostJSON(path, map[string]any{}).AssertOK()
	}

	client.PostJSON(path, map[string]any{}).AssertTooManyRequests()
}

func TestSummariesDoNotUseUpTheScreenshotLimit(t *testing.T) {
	client, bookmark, path := summaryBookmark(t)
	httpclienttest.New(client).Respond("example.com/*",
		httpclienttest.Text("<p>Text</p>").WithHeader("Content-Type", "text/html"))
	aitest.New(client).Respond(aitest.Text("요약"))
	queuetest.New(client)

	for range 10 {
		client.PostJSON(path, map[string]any{}).AssertOK()
	}

	client.PostJSON(fmt.Sprintf("/api/bookmarks/%d/screenshot", bookmark.ID), nil).AssertOK()
}
