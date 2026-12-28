package feature_test

import (
	"errors"
	"fmt"
	"strings"
	"testing"

	"go.laravel.com/aitest"
	"go.laravel.com/httpclienttest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	"app/agents"
	"app/database/factories"
	"app/models"
)

func tagSuggestionBookmark(t *testing.T) (*laraveltest.Client, models.User, models.Bookmark, string) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) {
		b.URL = "https://example.com/post"
		b.Title = "Octane 소개"
	})
	httpclienttest.New(client).Respond("example.com/*",
		httpclienttest.Text("<main><p>Octane keeps the app in memory.</p></main>").WithHeader("Content-Type", "text/html"))

	return client, user, bookmark, fmt.Sprintf("/api/bookmarks/%d/tag-suggestions", bookmark.ID)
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

// tagUsedElsewhere gives the user a tag on a fresh bookmark of theirs, so it counts as an existing tag.
func tagUsedElsewhere(t *testing.T, client *laraveltest.Client, user models.User, name string) {
	t.Helper()
	tagOn(t, client, user, client.Create(factories.Bookmark.For(user)), name)
}

func TestSuggestionsComeBackMarkedAsExistingOrNewAndNothingIsSaved(t *testing.T) {
	client, user, bookmark, path := tagSuggestionBookmark(t)
	tagUsedElsewhere(t, client, user, "php")
	aitest.ForAgent(aitest.New(client), agents.TagSuggester,
		aitest.Structured(agents.TagSuggestions{Tags: []string{"php", "performance"}}))

	client.PostJSON(path, map[string]any{}).
		AssertOK().
		AssertJSON(map[string]any{"suggestions": []any{
			map[string]any{"name": "php", "existing": true},
			map[string]any{"name": "performance", "existing": false},
		}})

	loaded, err := model.Query[models.Bookmark]().With("tags").Find(client.Context(), bookmark.ID)
	if err != nil {
		t.Fatal(err)
	}
	if len(loaded.Tags) != 0 {
		t.Fatalf("tags were saved: %v", loaded.Tags)
	}
}

func TestThePromptListsTheUsersTagsAndTheBookmarksTags(t *testing.T) {
	client, user, bookmark, path := tagSuggestionBookmark(t)
	tagUsedElsewhere(t, client, user, "php")
	tagUsedElsewhere(t, client, user, "php")
	tagUsedElsewhere(t, client, user, "rust")
	tagOn(t, client, user, bookmark, "laravel")
	fake := aitest.ForAgent(aitest.New(client), agents.TagSuggester,
		aitest.Structured(agents.TagSuggestions{Tags: []string{}}))

	client.PostJSON(path, map[string]any{}).AssertOK()

	fake.AssertPrompted(func(r aitest.RecordedRequest) bool {
		text := r.LastUserText()
		return strings.Contains(text, "The user's existing tags: php, laravel, rust") &&
			strings.Contains(text, "Tags already on this bookmark: laravel") &&
			strings.Contains(text, "<page>\nOctane keeps the app in memory.\n</page>")
	})
}

func TestTheReplyIsNormalizedAndTagsTheBookmarkHasAreDropped(t *testing.T) {
	client, user, bookmark, path := tagSuggestionBookmark(t)
	tagOn(t, client, user, bookmark, "laravel")
	aitest.ForAgent(aitest.New(client), agents.TagSuggester,
		aitest.Structured(agents.TagSuggestions{Tags: []string{" PHP ", "Laravel", "php"}}))

	client.PostJSON(path, map[string]any{}).
		AssertOK().
		AssertJSON(map[string]any{"suggestions": []any{map[string]any{"name": "php", "existing": false}}})
}

func TestMoreThanThreeTagsGetsOneRepairRequest(t *testing.T) {
	client, _, _, path := tagSuggestionBookmark(t)
	fake := aitest.ForAgent(aitest.New(client), agents.TagSuggester,
		aitest.Structured(agents.TagSuggestions{Tags: []string{"a", "b", "c", "d"}}),
		aitest.Structured(agents.TagSuggestions{Tags: []string{"a", "b", "c"}}))

	client.PostJSON(path, map[string]any{}).
		AssertOK().
		AssertJSONPath("suggestions.2.name", "c")

	fake.AssertPromptedCount(2)
	fake.AssertPrompted(func(r aitest.RecordedRequest) bool {
		return strings.Contains(r.LastUserText(), "failed schema validation")
	})
}

func TestAReplyThatStaysInvalidIsA502(t *testing.T) {
	client, _, _, path := tagSuggestionBookmark(t)
	aitest.ForAgent(aitest.New(client), agents.TagSuggester,
		aitest.Structured(map[string]any{"labels": []string{"php"}}),
		aitest.Structured(map[string]any{"labels": []string{"php"}}))

	client.PostJSON(path, map[string]any{}).
		AssertStatus(502).
		AssertJSON(map[string]any{"message": "AI 태그 추천을 만들지 못했습니다. 잠시 후 다시 시도해주세요"})
}

func TestTagSuggestionsForAnotherUsersBookmarkAreNotFound(t *testing.T) {
	owner, _, _, path := tagSuggestionBookmark(t)
	stranger := owner.Create(factories.User)
	client := owner.ActingAs(&stranger)
	fake := aitest.New(client)

	client.PostJSON(path, map[string]any{}).AssertNotFound()

	fake.AssertNothingPrompted()
}

func TestAPageWithoutTextGetsNoTagSuggestions(t *testing.T) {
	client, user := actingUser(t)
	bookmark := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) { b.URL = "https://example.org/empty" })
	httpclienttest.New(client).Respond("example.org/*",
		httpclienttest.Text("<body><script>x()</script></body>").WithHeader("Content-Type", "text/html"))
	fake := aitest.New(client)

	client.PostJSON(fmt.Sprintf("/api/bookmarks/%d/tag-suggestions", bookmark.ID), map[string]any{}).
		AssertUnprocessable().
		AssertJSON(map[string]any{"message": "태그를 추천할 본문이 없는 페이지입니다"})

	fake.AssertNothingPrompted()
}

func TestAFailedTagSuggestionCallIsA502(t *testing.T) {
	client, _, _, path := tagSuggestionBookmark(t)
	aitest.ForAgent(aitest.New(client), agents.TagSuggester, aitest.Fail(errors.New("down")))

	client.PostJSON(path, map[string]any{}).AssertStatus(502)
}

func TestTagSuggestionsHaveTheirOwnRateLimit(t *testing.T) {
	client, _, _, path := tagSuggestionBookmark(t)
	// Queued replies are used once, so answer every call from a function.
	aitest.New(client).RespondFunc(func(r aitest.RecordedRequest) (aitest.Reply, error) {
		if r.Agent == agents.TagSuggester.Name() {
			return aitest.Structured(agents.TagSuggestions{Tags: []string{"php"}}), nil
		}
		return aitest.Text("요약"), nil
	})

	for range 10 {
		client.PostJSON(path, map[string]any{}).AssertOK()
	}
	client.PostJSON(path, map[string]any{}).AssertTooManyRequests()

	// Summaries count separately.
	client.PostJSON(strings.TrimSuffix(path, "tag-suggestions")+"summary", map[string]any{}).AssertOK()
}
