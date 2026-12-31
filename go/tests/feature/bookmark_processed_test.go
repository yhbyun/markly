package feature_test

import (
	"errors"
	"fmt"
	"testing"

	"go.laravel.com/aitest"
	"go.laravel.com/broadcast"
	"go.laravel.com/broadcasttest"
	"go.laravel.com/event"
	"go.laravel.com/laraveltest"
	"go.laravel.com/process"
	"go.laravel.com/processtest"
	"go.laravel.com/queuetest"

	"app/agents"
	"app/database/factories"
	"app/events"
	"app/jobs"
	"app/models"
	"app/tests"
)

// processedFor matches the BookmarkProcessed broadcast for the bookmark, queued on the broadcasts queue.
func processedFor(bookmark models.Bookmark) func(events.BookmarkProcessed, broadcasttest.Broadcast) bool {
	return func(e events.BookmarkProcessed, b broadcasttest.Broadcast) bool {
		return e.BookmarkID == bookmark.ID && e.UserID == bookmark.UserID && b.Queued && b.Queue == "broadcasts"
	}
}

func TestBookmarkProcessedGoesToTheOwnersChannelWithTheIDOnly(t *testing.T) {
	client := tests.New(t)
	broadcasts := broadcasttest.New(client)

	if err := event.Dispatch(client.Context(), events.BookmarkProcessed{BookmarkID: 7, UserID: 3}); err != nil {
		t.Fatal(err)
	}

	sent := broadcasts.Named("BookmarkProcessed")
	if len(sent) != 1 {
		t.Fatalf("broadcasts: %v", broadcasts.Broadcasts())
	}
	if payload := sent[0].Payload(); sent[0].Channels[0] != broadcast.Private("users.3") || len(payload) != 1 || payload["id"] != 7.0 {
		t.Errorf("went to %v with %v", sent[0].Channels, payload)
	}
}

// Screenshots

func TestAStoredScreenshotBroadcastsBookmarkProcessed(t *testing.T) {
	client := tests.New(t, laraveltest.FakeDisk())
	bookmark := client.Create(factories.Bookmark, func(b *models.Bookmark) { b.ThumbnailStatus = "pending" })
	fakeBrowser(client)
	broadcasts := broadcasttest.New(client)

	client.Attempt(jobs.CaptureScreenshot{BookmarkID: bookmark.ID, URL: bookmark.URL}).AssertSucceeded()

	broadcasts.AssertBroadcasted(processedFor(bookmark))
}

func TestAFailedScreenshotBroadcastsBookmarkProcessedToo(t *testing.T) {
	client := tests.New(t, laraveltest.FakeDisk())
	bookmark := client.Create(factories.Bookmark, func(b *models.Bookmark) { b.ThumbnailStatus = "pending" })
	servicesOf(client).Screenshots.ChromiumPath = "chromium"
	processtest.New(client).Respond("*", processtest.AnswerFunc(func(*process.Command) processtest.Answer {
		return processtest.Result{ExitCode: 1}
	}))
	broadcasts := broadcasttest.New(client)

	client.Attempt(jobs.CaptureScreenshot{BookmarkID: bookmark.ID, URL: bookmark.URL}).AssertSucceeded()

	client.AssertDatabaseHas("bookmarks", map[string]any{"id": bookmark.ID, "thumbnail_status": "failed"})
	broadcasts.AssertBroadcasted(processedFor(bookmark))
}

func TestAScreenshotJobForAnOldURLBroadcastsNothing(t *testing.T) {
	client := tests.New(t)
	bookmark := client.Create(factories.Bookmark, func(b *models.Bookmark) { b.URL = "https://example.com/new" })
	fakeBrowser(client)
	broadcasts := broadcasttest.New(client)

	client.Attempt(jobs.CaptureScreenshot{BookmarkID: bookmark.ID, URL: "https://example.com/old"}).AssertSucceeded()

	broadcasts.AssertNothingBroadcasted()
}

// Analyses

func TestAFinishedAnalysisBroadcastsBookmarkProcessed(t *testing.T) {
	client, _, bookmark := analysisBookmark(t)
	aitest.New(client).
		For(agents.BookmarkSummarizer.Name(), aitest.Text("요약")).
		For(agents.TagSuggester.Name(), aitest.Structured(agents.TagSuggestions{Tags: []string{"php"}}))
	broadcasts := broadcasttest.New(client)

	client.Attempt(jobs.AnalyzeBookmark{BookmarkID: bookmark.ID, URL: bookmark.URL}).AssertSucceeded()

	broadcasts.AssertBroadcasted(processedFor(bookmark))
}

func TestAnAnalysisThatGivesUpBroadcastsBookmarkProcessed(t *testing.T) {
	client, user := actingUser(t)
	// An internal address is refused before any request, so the job gives up at once.
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) {
		b.URL = "http://169.254.169.254/"
		b.AIStatus = "pending"
	})
	aitest.New(client)
	broadcasts := broadcasttest.New(client)

	client.Attempt(jobs.AnalyzeBookmark{BookmarkID: bookmark.ID, URL: bookmark.URL}).AssertSucceeded()

	client.AssertDatabaseHas("bookmarks", map[string]any{"id": bookmark.ID, "ai_status": "failed"})
	broadcasts.AssertBroadcasted(processedFor(bookmark))
}

func TestARetryableAnalysisErrorBroadcastsNothingUntilTheLastTry(t *testing.T) {
	client, _, bookmark := analysisBookmark(t)
	down := errors.New("overloaded")
	aitest.New(client).RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) { return aitest.Fail(down), nil })
	broadcasts := broadcasttest.New(client)
	job := jobs.AnalyzeBookmark{BookmarkID: bookmark.ID, URL: bookmark.URL}

	client.Attempt(job).AssertFailedWith(down)
	broadcasts.AssertNothingBroadcasted()

	if err := job.Failed(client.Context(), down); err != nil {
		t.Fatal(err)
	}
	broadcasts.AssertBroadcasted(processedFor(bookmark))
}

// Starting the work again

func TestRetryingAScreenshotOrAnalyzingAgainTellsTheOtherTabs(t *testing.T) {
	client, user := actingUser(t)
	queuetest.New(client)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) { b.ThumbnailStatus = "failed" })
	broadcasts := broadcasttest.New(client)
	path := fmt.Sprintf("/api/bookmarks/%d", bookmark.ID)

	client.WithHeader("X-Socket-ID", "1234.5678").PostJSON(path+"/screenshot", nil).AssertOK()
	client.WithHeader("X-Socket-ID", "1234.5678").PostJSON(path+"/analysis", nil).AssertStatus(202)

	broadcasts.AssertBroadcastedTimes[events.BookmarkSaved](2)
	broadcasts.AssertBroadcasted(func(_ events.BookmarkSaved, b broadcasttest.Broadcast) bool {
		return b.Socket == "1234.5678" && b.Queue == "broadcasts"
	})
}
