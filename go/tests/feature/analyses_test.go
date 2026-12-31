package feature_test

import (
	"errors"
	"fmt"
	"slices"
	"strings"
	"testing"
	"time"

	"go.laravel.com/aitest"
	"go.laravel.com/db"
	"go.laravel.com/httpclienttest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/queuetest"

	"app/agents"
	"app/database/factories"
	"app/jobs"
	"app/models"
)

func analysisBookmark(t *testing.T) (*laraveltest.Client, models.User, models.Bookmark) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) {
		b.URL = "https://example.com/post"
		b.Title = "Octane 소개"
		b.AIStatus = "pending"
	})
	httpclienttest.New(client).Respond("example.com/*",
		httpclienttest.Text("<main><p>Octane keeps the app in memory.</p><script>steal()</script></main>").
			WithHeader("Content-Type", "text/html"))

	return client, user, bookmark
}

func reload(t *testing.T, client *laraveltest.Client, id int64) models.Bookmark {
	t.Helper()
	b, err := model.Query[models.Bookmark]().Find(client.Context(), id)
	if err != nil {
		t.Fatal(err)
	}
	return b
}

// tagOn puts the user's tag of that name (created if needed) on the bookmark.
func tagOn(t *testing.T, client *laraveltest.Client, user models.User, bookmark models.Bookmark, name string) {
	t.Helper()
	tag, _, err := model.FirstOrCreate[models.Tag](client.Context(), map[string]any{"user_id": user.ID, "name": name}, nil)
	if err != nil {
		t.Fatal(err)
	}
	if err := model.AttachTo(client.Context(), &bookmark, "tags", tag.ID); err != nil {
		t.Fatal(err)
	}
}

func TestTheJobStoresASummaryAndCleanedTagSuggestions(t *testing.T) {
	client, user, bookmark := analysisBookmark(t)
	tagOn(t, client, user, client.Create(factories.Bookmark.For(user)), "php")
	tagOn(t, client, user, bookmark, "laravel")
	fake := aitest.New(client).
		For(agents.BookmarkSummarizer.Name(), aitest.Text("Octane은 앱을 메모리에 올려 두고 요청을 처리한다.")).
		For(agents.TagSuggester.Name(), aitest.Structured(agents.TagSuggestions{Tags: []string{" PHP ", "Laravel", "octane"}}))

	client.Attempt(jobs.AnalyzeBookmark{BookmarkID: bookmark.ID, URL: bookmark.URL}).AssertSucceeded()

	fake.AssertPrompted(func(r aitest.RecordedRequest) bool {
		return r.Agent == agents.BookmarkSummarizer.Name() &&
			strings.Contains(r.LastUserText(), "<page>\nOctane keeps the app in memory.\n</page>") &&
			!strings.Contains(r.LastUserText(), "steal()")
	})
	fake.AssertPrompted(func(r aitest.RecordedRequest) bool {
		return r.Agent == agents.TagSuggester.Name() &&
			strings.Contains(r.LastUserText(), "The user's existing tags: laravel, php") &&
			strings.Contains(r.LastUserText(), "Tags already on this bookmark: laravel")
	})

	fresh := reload(t, client, bookmark.ID)
	if fresh.Summary == nil || *fresh.Summary != "Octane은 앱을 메모리에 올려 두고 요청을 처리한다." || fresh.SummarizedAt == nil {
		t.Fatalf("summary not stored: %v", fresh.Summary)
	}
	if fresh.AIStatus != "ready" || fresh.SuggestedTags == nil || !slices.Equal(fresh.SuggestedTags.V, []string{"php", "octane"}) {
		t.Fatalf("got status %q suggestions %v", fresh.AIStatus, fresh.SuggestedTags)
	}
}

func TestAnAnalysisForAnOldURLDoesNothing(t *testing.T) {
	client, _, bookmark := analysisBookmark(t)
	fake := aitest.New(client)

	client.Attempt(jobs.AnalyzeBookmark{BookmarkID: bookmark.ID, URL: "https://example.com/old"}).AssertSucceeded()

	fake.AssertNothingPrompted()
	if got := reload(t, client, bookmark.ID).AIStatus; got != "pending" {
		t.Fatalf("status %q", got)
	}
}

func TestAPageThatCannotBeReadFailsWithoutCallingTheModels(t *testing.T) {
	for name, url := range map[string]string{
		"unreachable":      "https://example.org/down",
		"internal address": "http://169.254.169.254/latest/meta-data/",
		"no text":          "https://example.net/empty",
	} {
		t.Run(name, func(t *testing.T) {
			client, user := actingUser(t)
			bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) { b.URL = url; b.AIStatus = "pending" })
			httpclienttest.New(client).
				Respond("example.org/*", httpclienttest.Status(503)).
				Respond("example.net/*", httpclienttest.Text("<body><script>x()</script></body>").WithHeader("Content-Type", "text/html"))
			fake := aitest.New(client)

			client.Attempt(jobs.AnalyzeBookmark{BookmarkID: bookmark.ID, URL: url}).AssertSucceeded()

			fake.AssertNothingPrompted()
			if got := reload(t, client, bookmark.ID).AIStatus; got != "failed" {
				t.Fatalf("status %q", got)
			}
		})
	}
}

func TestAModelErrorIsRetriedAndTheLastFailureMarksTheBookmark(t *testing.T) {
	client, _, bookmark := analysisBookmark(t)
	down := errors.New("overloaded")
	aitest.New(client).RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) { return aitest.Fail(down), nil })
	job := jobs.AnalyzeBookmark{BookmarkID: bookmark.ID, URL: bookmark.URL}

	// Attempt runs one try without retrying or calling Failed: it reports whether a worker would retry.
	first := client.Attempt(job).AssertFailedWith(down)
	if !first.Retryable {
		t.Fatal("a model error should be retryable")
	}
	if got := reload(t, client, bookmark.ID).AIStatus; got != "pending" {
		t.Fatalf("status after a retryable error %q", got)
	}
	if opts := job.JobOptions(); opts.Tries != 3 || !slices.Equal(opts.Backoff, []time.Duration{10 * time.Second, 30 * time.Second}) {
		t.Fatalf("options %+v", opts)
	}

	// After the last try the worker calls Failed.
	if err := job.Failed(client.Context(), down); err != nil {
		t.Fatal(err)
	}
	if got := reload(t, client, bookmark.ID).AIStatus; got != "failed" {
		t.Fatalf("status after the last try %q", got)
	}
}

func TestANewBookmarkQueuesAnAnalysisOfItsURL(t *testing.T) {
	client, _ := actingUser(t)
	queued := queuetest.New(client)
	httpclienttest.New(client)

	client.PostJSON("/api/bookmarks", map[string]any{"url": "https://example.com/a", "title": "A"}).
		AssertJSONPath("aiStatus", "pending")

	queued.AssertPushed(func(job queuetest.Job[jobs.AnalyzeBookmark]) bool { return job.Job.URL == "https://example.com/a" })
}

func TestAChangedURLClearsTheOldResultsAndQueuesANewAnalysis(t *testing.T) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) {
		b.URL = "https://example.com/post"
		b.Summary = new("예전 요약")
		b.SuggestedTags = new(db.NewJSON([]string{"old"}))
	})
	queued := queuetest.New(client)
	path := fmt.Sprintf("/api/bookmarks/%d", bookmark.ID)

	client.PatchJSON(path, map[string]any{"title": "Renamed"}).AssertOK()
	queued.AssertNotPushed[jobs.AnalyzeBookmark]()

	client.PatchJSON(path, map[string]any{"url": "https://example.org/other"}).
		AssertOK().
		AssertJSON(map[string]any{"summary": nil, "suggestedTags": []any{}, "aiStatus": "pending"})
	queued.AssertPushed(func(job queuetest.Job[jobs.AnalyzeBookmark]) bool { return job.Job.URL == "https://example.org/other" })
}

func TestAnalyzeAgainAnswers202AndKeepsTheOldSummary(t *testing.T) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) {
		b.Summary = new("예전 요약")
		b.AIStatus = "ready"
	})
	queued := queuetest.New(client)

	client.PostJSON(fmt.Sprintf("/api/bookmarks/%d/analysis", bookmark.ID), map[string]any{}).
		AssertStatus(202).
		AssertJSON(map[string]any{"aiStatus": "pending", "summary": "예전 요약"})

	queued.AssertPushedTimes[jobs.AnalyzeBookmark](1)
}

func TestAnotherUsersBookmarkCannotBeAnalyzed(t *testing.T) {
	owner, user := actingUser(t)
	bookmark := owner.Create(factories.Bookmark.For(user))
	stranger := owner.Create(factories.User)
	client := owner.ActingAs(&stranger)
	queued := queuetest.New(client)

	client.PostJSON(fmt.Sprintf("/api/bookmarks/%d/analysis", bookmark.ID), map[string]any{}).AssertNotFound()

	queued.AssertNothingPushed()
}

func TestAnalysesAreRateLimitedPerUser(t *testing.T) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For(user))
	queuetest.New(client)
	path := fmt.Sprintf("/api/bookmarks/%d/analysis", bookmark.ID)

	for range 10 {
		client.PostJSON(path, map[string]any{}).AssertStatus(202)
	}
	client.PostJSON(path, map[string]any{}).AssertTooManyRequests()
}

func TestASuggestionTheUserAddedAsATagIsNoLongerListed(t *testing.T) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) {
		b.SuggestedTags = new(db.NewJSON([]string{"php", "octane"}))
	})

	client.PatchJSON(fmt.Sprintf("/api/bookmarks/%d", bookmark.ID), map[string]any{"tags": []string{"php"}}).
		AssertOK().
		AssertJSON(map[string]any{"suggestedTags": []any{"octane"}})
}

func TestDismissingClearsTheSuggestions(t *testing.T) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) {
		b.SuggestedTags = new(db.NewJSON([]string{"php"}))
	})

	client.DeleteJSON(fmt.Sprintf("/api/bookmarks/%d/suggested-tags", bookmark.ID)).
		AssertOK().
		AssertJSON(map[string]any{"suggestedTags": []any{}})

	if reload(t, client, bookmark.ID).SuggestedTags != nil {
		t.Fatal("suggestions not cleared")
	}
}
