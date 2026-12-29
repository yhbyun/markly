package feature_test

import (
	"encoding/json"
	"errors"
	"fmt"
	"regexp"
	"strings"
	"testing"

	"go.laravel.com/aitest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/webtest"

	"app/database/factories"
	"app/models"
)

type sseEvent struct {
	name string
	data map[string]any
}

var sseLine = regexp.MustCompile(`(?m)^event: (.+)\ndata: (.+)$`)

// postStream posts a JSON body asking for server-sent events. PostJSON would ask for JSON.
func postStream(client *laraveltest.Client, body map[string]any) *webtest.Response {
	encoded, _ := json.Marshal(body)
	return client.WithHeader("Accept", "text/event-stream").PostBody("/api/ask", "application/json", encoded)
}

// askStream posts a question asking for server-sent events and returns the events.
func askStream(t *testing.T, client *laraveltest.Client, body map[string]any) []sseEvent {
	t.Helper()
	res := postStream(client, body).AssertOK()
	if ct := res.Header.Get("Content-Type"); !strings.Contains(ct, "text/event-stream") {
		t.Fatalf("content type %q", ct)
	}
	var events []sseEvent
	for _, m := range sseLine.FindAllStringSubmatch(res.Body, -1) {
		var data map[string]any
		if err := json.Unmarshal([]byte(m[2]), &data); err != nil {
			t.Fatalf("event %s data %q: %v", m[1], m[2], err)
		}
		events = append(events, sseEvent{m[1], data})
	}
	if len(events) == 0 {
		t.Fatalf("no events in %q", res.Body)
	}
	return events
}

func TestTheAnswerStreamsAsDeltasAndEndsWithTheWholeAnswer(t *testing.T) {
	client, user := actingUser(t)
	octane := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) { b.Title = "Octane"; b.URL = "https://laravel.com/docs/octane" })
	answer := fmt.Sprintf("Octane은 [#%d]에 있어요.", octane.ID)
	scripted(client, answer)

	events := askStream(t, client, map[string]any{"question": "Octane 글?"})

	var text strings.Builder
	for _, e := range events {
		if e.name == "delta" {
			text.WriteString(e.data["text"].(string))
		}
	}
	done := events[len(events)-1]
	if text.String() != answer || done.name != "done" || done.data["answer"] != answer {
		t.Fatalf("deltas %q, last event %+v", text.String(), done)
	}
	sources := done.data["sources"].([]any)
	if len(sources) != 1 || sources[0].(map[string]any)["title"] != "Octane" || done.data["conversation_id"] == "" {
		t.Fatalf("done %+v", done.data)
	}
}

func TestASearchShowsUpAsAToolEventBeforeTheAnswer(t *testing.T) {
	client, _ := actingUser(t)
	scripted(client, "없어요.", aitest.Call("search_bookmarks", map[string]any{"query": "octane"}))

	events := askStream(t, client, map[string]any{"question": "Octane 글?"})

	if events[0].name != "tool" || events[0].data["name"] != "search_bookmarks" {
		t.Fatalf("first event %+v", events[0])
	}
	if last := events[len(events)-1]; last.name != "done" || last.data["answer"] != "없어요." {
		t.Fatalf("last event %+v", last)
	}
}

func TestAStreamedAnswerContinuesTheConversation(t *testing.T) {
	client, _ := actingUser(t)
	aitest.New(client).RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) { return aitest.Text("네."), nil })

	first := askStream(t, client, map[string]any{"question": "하나"})
	id := first[len(first)-1].data["conversation_id"]
	second := askStream(t, client, map[string]any{"question": "둘", "conversation_id": id})

	if got := second[len(second)-1].data["conversation_id"]; got != id {
		t.Fatalf("continued in %v, want %v", got, id)
	}
}

func TestAModelFailureWhileStreamingEndsWithAnErrorEvent(t *testing.T) {
	client, _ := actingUser(t)
	aitest.New(client).Respond(aitest.Fail(errors.New("down")))

	events := askStream(t, client, map[string]any{"question": "hi"})

	if last := events[len(events)-1]; last.name != "error" || last.data["message"] != "AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요" {
		t.Fatalf("last event %+v", last)
	}
}

func TestAnEmptyStreamedAnswerEndsWithAnErrorEvent(t *testing.T) {
	client, _ := actingUser(t)
	scripted(client, "   ")

	events := askStream(t, client, map[string]any{"question": "hi"})

	if last := events[len(events)-1]; last.name != "error" || last.data["message"] != "AI가 답을 마무리하지 못했습니다. 질문을 바꿔 다시 시도해주세요" {
		t.Fatalf("last event %+v", last)
	}
}

func TestBadInputAndAnotherUsersConversationAreRefusedBeforeTheStream(t *testing.T) {
	client, _ := actingUser(t)
	fake := aitest.New(client)
	postStream(client, map[string]any{}).AssertUnprocessable()
	postStream(client, map[string]any{"question": "hi", "conversation_id": "0195f2a0-0000-7000-8000-000000000000"}).AssertNotFound()

	fake.AssertNothingPrompted()
}
