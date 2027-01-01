package feature_test

import (
	"fmt"
	"testing"
	"time"

	"go.laravel.com/httpclienttest"
	"go.laravel.com/queuetest"
	"go.laravel.com/webtest"

	"app/database/factories"
	"app/jobs"
	"app/models"
)

func html(title string) httpclienttest.Answer {
	return httpclienttest.Text("<title>"+title+"</title>").WithHeader("Content-Type", "text/html")
}

func TestAPagePastedAgainIsReadFromTheCacheOnceForTheFormAndTheSaveTogether(t *testing.T) {
	client, _ := actingUser(t)
	pages := httpclienttest.New(client).Respond("example.com/*", html("Queues"))
	queuetest.New(client)

	client.PostJSON("/api/meta", map[string]any{"url": "https://example.com/queues"}).AssertJSONPath("title", "Queues")
	client.PostJSON("/api/meta", map[string]any{"url": "https://example.com/queues"}).AssertJSONPath("title", "Queues")
	client.PostJSON("/api/bookmarks", map[string]any{"url": "https://example.com/queues"}).AssertCreated().AssertJSONPath("title", "Queues")

	pages.AssertSentCount(1)
}

func TestAPageThatCouldNotBeReadIsNotCached(t *testing.T) {
	client, _ := actingUser(t)
	httpclienttest.New(client).Respond("example.com/*", httpclienttest.NewSequence(httpclienttest.Status(500), html("Back up")))

	client.PostJSON("/api/meta", map[string]any{"url": "https://example.com/flaky"}).AssertStatus(400)
	client.PostJSON("/api/meta", map[string]any{"url": "https://example.com/flaky"}).AssertJSONPath("title", "Back up")
}

func TestAfterAnHourTheOldMetaIsServedAtOnceAndRefreshedInTheBackground(t *testing.T) {
	client, _ := actingUser(t)
	pages := httpclienttest.New(client).Respond("example.com/*", httpclienttest.NewSequence(html("Old"), html("New"), html("Newest")))
	meta := func() *webtest.Response {
		return client.PostJSON("/api/meta", map[string]any{"url": "https://example.com/post"})
	}
	meta().AssertJSONPath("title", "Old")

	client.Travel(2 * time.Hour)
	meta().AssertJSONPath("title", "Old")
	// The refresh runs in a goroutine after the response: wait for its request.
	for deadline := time.Now().Add(2 * time.Second); len(pages.Sent()) < 2 && time.Now().Before(deadline); {
		time.Sleep(10 * time.Millisecond)
	}
	time.Sleep(50 * time.Millisecond) // and for the store write after it
	meta().AssertJSONPath("title", "New")

	// Past a day the value is gone, and the request waits for a fresh read.
	client.Travel(48 * time.Hour)
	meta().AssertJSONPath("title", "Newest")
}

func TestPressingAnalyzeTwiceQueuesOneJob(t *testing.T) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For(user))
	queued := queuetest.New(client)
	path := fmt.Sprintf("/api/bookmarks/%d/analysis", bookmark.ID)

	client.PostJSON(path, map[string]any{}).AssertStatus(202)
	client.PostJSON(path, map[string]any{}).AssertStatus(202)

	queued.AssertPushedTimes[jobs.AnalyzeBookmark](1)
}

func TestAJobForANewURLIsQueuedWhileTheOldOneWaits(t *testing.T) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) { b.URL = "https://example.com/post" })
	queued := queuetest.New(client)
	httpclienttest.New(client)

	client.PostJSON(fmt.Sprintf("/api/bookmarks/%d/analysis", bookmark.ID), map[string]any{}).AssertStatus(202)
	client.PatchJSON(fmt.Sprintf("/api/bookmarks/%d", bookmark.ID), map[string]any{"url": "https://example.com/other"}).AssertOK()

	queued.AssertPushedTimes[jobs.AnalyzeBookmark](2)
}
