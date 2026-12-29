package feature_test

import (
	"fmt"
	"testing"
	"time"

	"go.laravel.com/ai"
	"go.laravel.com/aitest"
	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/httpclienttest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/queuetest"

	"app/agents"
	"app/database/factories"
	"app/jobs"
	"app/models"
	"app/support/aibudget"
	"app/tests"
)

type usageRow struct {
	Feature      string `json:"feature"`
	Model        string `json:"model"`
	InputTokens  uint64 `json:"input_tokens"`
	OutputTokens uint64 `json:"output_tokens"`
}

// budgeted signs in a user who may spend 10,000 tokens a day.
func budgeted(t *testing.T) (*laraveltest.Client, models.User) {
	client, user := actingUser(t)
	servicesOf(client).AITokensPerDay = 10_000
	return client, user
}

// spent records tokens the user spent ago.
func spent(t *testing.T, client *laraveltest.Client, userID int64, tokens int, ago time.Duration) {
	t.Helper()
	err := db.Table("ai_usages").Insert(client.Context(), db.Values{
		"user_id": userID, "feature": "ask", "input_tokens": tokens, "output_tokens": 0,
		"created_at": date.Now(client.Context()).Add(-ago),
	})
	if err != nil {
		t.Fatal(err)
	}
}

func usageRows(t *testing.T, client *laraveltest.Client, userID int64) []usageRow {
	t.Helper()
	rows, err := db.Table("ai_usages").Where("user_id", "=", userID).OrderBy("id").Get[usageRow](client.Context())
	if err != nil {
		t.Fatal(err)
	}
	return rows
}

func used(t *testing.T, client *laraveltest.Client, userID int64) int64 {
	t.Helper()
	n, err := aibudget.Used(client.Context(), userID)
	if err != nil {
		t.Fatal(err)
	}
	return n
}

// Recording

func TestAQuestionRecordsTheTokensOfEveryStep(t *testing.T) {
	client, user := budgeted(t)
	aitest.New(client).For(agents.BookmarkAssistant.Name(),
		aitest.Call("search_bookmarks", map[string]any{"query": "octane"}).WithUsage(ai.Usage{InputTokens: 1_000, OutputTokens: 50}),
		aitest.Text("없어요.").WithUsage(ai.Usage{InputTokens: 1_200, OutputTokens: 80}),
	)

	client.PostJSON("/api/ask", map[string]any{"question": "Octane?"}).AssertOK()

	rows := usageRows(t, client, user.ID)
	if len(rows) != 1 || rows[0].Feature != "ask" || rows[0].Model == "" || rows[0].InputTokens != 2_200 || rows[0].OutputTokens != 130 {
		t.Fatalf("rows %+v", rows)
	}
}

func TestAStreamedQuestionRecordsItsTokens(t *testing.T) {
	client, user := budgeted(t)
	aitest.New(client).For(agents.BookmarkAssistant.Name(), aitest.Text("스트림 답이에요.").WithUsage(ai.Usage{InputTokens: 900, OutputTokens: 40}))

	askStream(t, client, map[string]any{"question": "Octane?"})

	rows := usageRows(t, client, user.ID)
	if len(rows) != 1 || rows[0].Feature != "ask" || rows[0].InputTokens != 900 || rows[0].OutputTokens != 40 {
		t.Fatalf("rows %+v", rows)
	}
}

func TestAnAnalysisRecordsTheSummaryAndTheTagRunSeparately(t *testing.T) {
	client, user, bookmark := analysisBookmark(t)
	aitest.New(client).
		For(agents.BookmarkSummarizer.Name(), aitest.Text("요약.").WithUsage(ai.Usage{InputTokens: 2_000, OutputTokens: 90})).
		For(agents.TagSuggester.Name(), aitest.Structured(agents.TagSuggestions{Tags: []string{"php"}}).WithUsage(ai.Usage{InputTokens: 2_100, OutputTokens: 15}))

	client.Attempt(jobs.AnalyzeBookmark{BookmarkID: bookmark.ID, URL: bookmark.URL}).AssertSucceeded()

	rows := usageRows(t, client, user.ID)
	if len(rows) != 2 || rows[0].Feature != "summary" || rows[0].InputTokens != 2_000 || rows[1].Feature != "tags" || rows[1].OutputTokens != 15 {
		t.Fatalf("rows %+v", rows)
	}
	if n := used(t, client, user.ID); n != 4_205 {
		t.Fatalf("used %d", n)
	}
}

// The limit

func TestOnlyTheLast24HoursCount(t *testing.T) {
	client, user := budgeted(t)
	spent(t, client, user.ID, 7_000, 25*time.Hour)
	spent(t, client, user.ID, 3_000, 23*time.Hour)
	other := client.Create(factories.User)
	spent(t, client, other.ID, 9_000, time.Hour)

	client.GetJSON("/api/ai/usage").AssertOK().AssertJSON(map[string]any{"used": 3_000, "limit": 10_000})
}

func TestTheUsageEndpointNeedsASignedInUser(t *testing.T) {
	tests.New(t).GetJSON("/api/ai/usage").AssertUnauthorized()
}

func TestAQuestionPastTheLimitIsRefusedBeforeTheModelIsCalled(t *testing.T) {
	client, user := budgeted(t)
	fake := scripted(client, "답")
	spent(t, client, user.ID, 10_000, time.Hour)

	client.PostJSON("/api/ask", map[string]any{"question": "Octane?"}).
		AssertStatus(429).
		AssertJSONPath("message", aibudget.Message)
	postStream(client, map[string]any{"question": "Octane?"}).
		AssertStatus(429).
		AssertJSONPath("message", aibudget.Message)

	fake.AssertNothingPrompted()
}

func TestTheRunThatCrossesTheLimitStillFinishes(t *testing.T) {
	client, user := budgeted(t)
	aitest.New(client).For(agents.BookmarkAssistant.Name(), aitest.Text("답이에요.").WithUsage(ai.Usage{InputTokens: 3_000, OutputTokens: 100}))
	spent(t, client, user.ID, 9_000, time.Hour)

	client.PostJSON("/api/ask", map[string]any{"question": "Octane?"}).AssertOK()

	if n := used(t, client, user.ID); n != 12_100 {
		t.Fatalf("used %d", n)
	}
	client.PostJSON("/api/ask", map[string]any{"question": "하나 더"}).AssertStatus(429)
}

func TestAnAnalysisRequestPastTheLimitIsRefusedAndNothingIsQueued(t *testing.T) {
	client, user := budgeted(t)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) {
		b.Summary = new("예전 요약")
		b.AIStatus = "ready"
	})
	queued := queuetest.New(client)
	spent(t, client, user.ID, 10_000, time.Hour)

	client.PostJSON(fmt.Sprintf("/api/bookmarks/%d/analysis", bookmark.ID), map[string]any{}).
		AssertStatus(429).
		AssertJSONPath("message", aibudget.Message)

	queued.AssertNothingPushed()
	if b := reload(t, client, bookmark.ID); b.AIStatus != "ready" || b.Summary == nil || *b.Summary != "예전 요약" {
		t.Fatalf("bookmark %+v", b)
	}
}

func TestANewBookmarkPastTheLimitIsSavedWithoutAnAnalysis(t *testing.T) {
	client, user := budgeted(t)
	queued := queuetest.New(client)
	httpclienttest.New(client)
	spent(t, client, user.ID, 10_000, time.Hour)

	client.PostJSON("/api/bookmarks", map[string]any{"url": "https://example.com/new", "title": "새 글"}).
		AssertStatus(201).
		AssertJSONPath("aiStatus", "none")

	queued.AssertPushedTimes[jobs.AnalyzeBookmark](0)
}

func TestAQueuedAnalysisDoesNotCallTheModelsOnceTheBudgetIsUsedUp(t *testing.T) {
	client, user, bookmark := analysisBookmark(t)
	servicesOf(client).AITokensPerDay = 10_000
	fake := aitest.New(client)
	spent(t, client, user.ID, 10_000, time.Hour)

	client.Attempt(jobs.AnalyzeBookmark{BookmarkID: bookmark.ID, URL: bookmark.URL}).AssertSucceeded()

	if b := reload(t, client, bookmark.ID); b.AIStatus != "failed" {
		t.Fatalf("ai status %q", b.AIStatus)
	}
	fake.AssertNothingPrompted()
}
