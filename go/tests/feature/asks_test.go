package feature_test

import (
	"errors"
	"fmt"
	"strings"
	"testing"

	"go.laravel.com/aitest"
	"go.laravel.com/laraveltest"

	"app/agents"
	"app/database/factories"
	"app/models"
	"app/tests"
)

func ownBookmark(t *testing.T, client *laraveltest.Client, user models.User, title, summary string, tags ...string) models.Bookmark {
	t.Helper()
	b := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) {
		b.Title = title
		if summary != "" {
			b.Summary = &summary
		}
	})
	for _, name := range tags {
		tagOn(t, client, user, b, name)
	}
	return b
}

// toolOutputs is every tool result the model was sent, as raw JSON text. The last request
// carries the whole history, so it holds each result once.
func toolOutputs(fake *aitest.Fake) string {
	var out []string
	requests := fake.Requests()
	if len(requests) > 0 {
		for _, m := range requests[len(requests)-1].Request.Messages {
			for _, res := range m.ToolResults() {
				out = append(out, res.Name+":"+string(res.Output))
			}
		}
	}
	return strings.Join(out, "\n")
}

// scripted fakes the assistant: first the given tool calls, then the answer.
func scripted(client *laraveltest.Client, answer string, calls ...aitest.Reply) *aitest.Fake {
	replies := append(calls, aitest.Text(answer))
	return aitest.New(client).For(agents.BookmarkAssistant.Name(), replies...)
}

func TestSearchRunsForTheSignedInUserOnly(t *testing.T) {
	client, user := actingUser(t)
	octane := ownBookmark(t, client, user, "Octane worker mode", "")
	summary := ownBookmark(t, client, user, "A post", "FrankenPHP keeps workers warm.")
	ownBookmark(t, client, user, "Gardening", "")
	other := client.Create(factories.User)
	ownBookmark(t, client, other, "Octane secrets", "")
	// The database engine matches the query as one phrase; Meilisearch also matches single words
	// and meaning (hybrid_search_test.go checks what the tool sends it).
	fake := scripted(client, "있어요.",
		aitest.Call("search_bookmarks", map[string]any{"query": "octane"}),
		aitest.Call("search_bookmarks", map[string]any{"query": "frankenphp"}))

	client.PostJSON("/api/ask", map[string]any{"question": "Octane 글 있어?"}).AssertOK()

	got := toolOutputs(fake)
	for _, want := range []string{fmt.Sprintf(`"id":%d`, octane.ID), fmt.Sprintf(`"id":%d`, summary.ID), "FrankenPHP keeps workers warm."} {
		if !strings.Contains(got, want) {
			t.Fatalf("tool output misses %s:\n%s", want, got)
		}
	}
	if strings.Contains(got, "Gardening") || strings.Contains(got, "Octane secrets") {
		t.Fatalf("tool output has rows it should not:\n%s", got)
	}
	fake.AssertToolCalled("search_bookmarks")
}

func TestSearchFiltersByTagAndTreatsWildcardsAsText(t *testing.T) {
	client, user := actingUser(t)
	tagged := ownBookmark(t, client, user, "Queues", "", "php")
	ownBookmark(t, client, user, "Queues in Go", "", "go")
	fake := scripted(client, "끝.",
		aitest.Call("search_bookmarks", map[string]any{"query": "", "tag": " PHP "}),
		aitest.Call("search_bookmarks", map[string]any{"query": "%%"}))

	client.PostJSON("/api/ask", map[string]any{"question": "php 글?"}).AssertOK()

	got := toolOutputs(fake)
	lines := strings.Split(got, "\n")
	if len(lines) != 2 || !strings.Contains(lines[0], fmt.Sprintf(`"id":%d`, tagged.ID)) || strings.Contains(lines[0], "Queues in Go") ||
		lines[1] != "search_bookmarks:[]" {
		t.Fatalf("got:\n%s", got)
	}
}

func TestATagNameIsAFilterNotAKeyword(t *testing.T) {
	client, user := actingUser(t)
	bread := ownBookmark(t, client, user, "Sourdough basics", "", "baking")
	fake := scripted(client, "끝.",
		aitest.Call("search_bookmarks", map[string]any{"query": "baking"}),
		aitest.Call("search_bookmarks", map[string]any{"query": "", "tag": "baking"}))

	client.PostJSON("/api/ask", map[string]any{"question": "빵?"}).AssertOK()

	// The index holds no tags.
	lines := strings.Split(toolOutputs(fake), "\n")
	if len(lines) != 2 || lines[0] != "search_bookmarks:[]" || !strings.Contains(lines[1], fmt.Sprintf(`"id":%d`, bread.ID)) {
		t.Fatalf("got:\n%s", strings.Join(lines, "\n"))
	}
}

func TestAnEmptyAnswerIsA502(t *testing.T) {
	client, _ := actingUser(t)
	scripted(client, "  ")

	client.PostJSON("/api/ask", map[string]any{"question": "hi"}).
		AssertStatus(502).
		AssertJSONPath("message", "AI가 답을 마무리하지 못했습니다. 질문을 바꿔 다시 시도해주세요")
}

func TestAOneLetterKeywordStillSearches(t *testing.T) {
	client, user := actingUser(t)
	bread := ownBookmark(t, client, user, "빵 굽기", "")
	ownBookmark(t, client, user, "Octane", "")
	fake := scripted(client, "끝.", aitest.Call("search_bookmarks", map[string]any{"query": "빵"}))

	client.PostJSON("/api/ask", map[string]any{"question": "빵?"}).AssertOK()

	if got := toolOutputs(fake); !strings.Contains(got, fmt.Sprintf(`"id":%d`, bread.ID)) || strings.Contains(got, "Octane") {
		t.Fatalf("got:\n%s", got)
	}
}

func TestSearchReturnsAtMostEightBookmarks(t *testing.T) {
	client, user := actingUser(t)
	for i := range 10 {
		ownBookmark(t, client, user, fmt.Sprintf("Laravel tip %d", i), "")
	}
	fake := scripted(client, "끝.", aitest.Call("search_bookmarks", map[string]any{"query": "laravel"}))

	client.PostJSON("/api/ask", map[string]any{"question": "팁?"}).AssertOK()

	if n := strings.Count(toolOutputs(fake), `"id":`); n != agents.SearchLimit {
		t.Fatalf("got %d bookmarks", n)
	}
}

func TestListTagsShowsOnlyTheUsersTags(t *testing.T) {
	client, user := actingUser(t)
	ownBookmark(t, client, user, "A", "", "php", "octane")
	ownBookmark(t, client, user, "B", "", "php")
	ownBookmark(t, client, client.Create(factories.User), "C", "", "secret")
	fake := scripted(client, "끝.", aitest.Call("list_tags", map[string]any{}))

	client.PostJSON("/api/ask", map[string]any{"question": "태그?"}).AssertOK()

	if got := toolOutputs(fake); got != `list_tags:[{"name":"php","count":2},{"name":"octane","count":1}]` {
		t.Fatalf("got %s", got)
	}
}

func TestTheAnswerComesBackWithTheCitedBookmarksAsSources(t *testing.T) {
	client, user := actingUser(t)
	octane := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) { b.Title = "Octane"; b.URL = "https://laravel.com/docs/octane" })
	queues := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) { b.Title = "Queues"; b.URL = "https://laravel.com/docs/queues" })
	answer := fmt.Sprintf("Octane은 [#%d]에, 큐는 [#%d]와 [#%d]에 있어요.", octane.ID, queues.ID, octane.ID)
	scripted(client, answer)

	client.PostJSON("/api/ask", map[string]any{"question": "워커 관련 글?"}).
		AssertOK().
		AssertJSON(map[string]any{
			"answer": answer,
			"sources": []any{
				map[string]any{"id": octane.ID, "title": "Octane", "url": "https://laravel.com/docs/octane"},
				map[string]any{"id": queues.ID, "title": "Queues", "url": "https://laravel.com/docs/queues"},
			},
		})
}

func TestAnIDThatIsNotTheUsersBookmarkNeverBecomesASource(t *testing.T) {
	client, _ := actingUser(t)
	theirs := client.Create(factories.Bookmark.For(client.Create(factories.User)), func(b *models.Bookmark) { b.Title = "Private" })
	scripted(client, fmt.Sprintf("[#%d] 그리고 [#999999]", theirs.ID))

	res := client.PostJSON("/api/ask", map[string]any{"question": "아무거나"}).AssertOK().AssertJSON(map[string]any{"sources": []any{}})
	res.AssertDontSee("Private")
}

func TestAQuestionIsRequiredAndKeptShort(t *testing.T) {
	client, _ := actingUser(t)
	fake := aitest.New(client)

	client.PostJSON("/api/ask", map[string]any{}).AssertUnprocessable()
	client.PostJSON("/api/ask", map[string]any{"question": strings.Repeat("a", 501)}).AssertUnprocessable()

	fake.AssertNothingPrompted()
}

func TestGuestsCannotAsk(t *testing.T) {
	client := tests.New(t)
	fake := aitest.New(client)

	client.PostJSON("/api/ask", map[string]any{"question": "hi"}).AssertUnauthorized()

	fake.AssertNothingPrompted()
}

func TestAModelFailureIsA502(t *testing.T) {
	client, _ := actingUser(t)
	aitest.New(client).Respond(aitest.Fail(errors.New("down")))

	client.PostJSON("/api/ask", map[string]any{"question": "hi"}).
		AssertStatus(502).
		AssertJSONPath("message", "AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요")
}

func TestAskingIsLimitedToTenQuestionsAMinute(t *testing.T) {
	client, _ := actingUser(t)
	aitest.New(client).RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) { return aitest.Text("없어요."), nil })

	for i := range 10 {
		client.PostJSON("/api/ask", map[string]any{"question": fmt.Sprintf("q%d", i)}).AssertOK()
	}
	client.PostJSON("/api/ask", map[string]any{"question": "q11"}).AssertTooManyRequests()
}

func TestTheLastStepHasNoToolsSoTheModelMustAnswer(t *testing.T) {
	client, _ := actingUser(t)
	search := aitest.Call("search_bookmarks", map[string]any{"query": "빵"})
	fake := scripted(client, "찾지 못했어요.", search, search, search, search)

	client.PostJSON("/api/ask", map[string]any{"question": "빵?"}).AssertOK().AssertJSONPath("answer", "찾지 못했어요.")

	requests := fake.Requests()
	if len(requests) != agents.AskSteps {
		t.Fatalf("got %d model calls", len(requests))
	}
	for i, r := range requests {
		last := i == agents.AskSteps-1
		if (r.Request.ToolChoice.Kind == "none") != last || strings.Contains(r.Request.Instructions, agents.LastStepNote) != last {
			t.Fatalf("step %d tool choice %q", i+1, r.Request.ToolChoice.Kind)
		}
	}
}
