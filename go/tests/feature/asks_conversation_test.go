package feature_test

import (
	"encoding/json"
	"fmt"
	"testing"
	"time"
	"unicode/utf8"

	"go.laravel.com/ai"
	"go.laravel.com/aitest"
	"go.laravel.com/laraveltest"

	"app/agents"
	"app/database/factories"
)

// ask posts a question and returns the conversation id from the answer.
func ask(t *testing.T, client *laraveltest.Client, question, conversationID string) string {
	t.Helper()
	body := map[string]any{"question": question}
	if conversationID != "" {
		body["conversation_id"] = conversationID
	}
	res := client.PostJSON("/api/ask", body).AssertOK()
	var out struct {
		ConversationID string `json:"conversation_id"`
	}
	if err := json.Unmarshal([]byte(res.Body), &out); err != nil || out.ConversationID == "" {
		t.Fatalf("no conversation id in %s", res.Body)
	}
	return out.ConversationID
}

// sent is the history the model got with a request, as "role: text" lines, tool messages included.
func sent(r aitest.RecordedRequest) []string {
	var lines []string
	for _, m := range r.Request.Messages {
		text := m.Text()
		for _, c := range m.ToolCalls() {
			text += "call " + c.Name
		}
		for _, res := range m.ToolResults() {
			text += "result " + res.Name
		}
		lines = append(lines, string(m.Role)+": "+text)
	}
	return lines
}

func TestAFirstQuestionStartsAConversationTheUserOwns(t *testing.T) {
	client, user := actingUser(t)
	scripted(client, "아직 없어요.")

	id := ask(t, client, "Octane 글 있어?", "")

	conv, err := ai.Conversations().Find(client.Context(), ai.ConversationID(id), ai.OwnerFor(user.ID))
	if err != nil {
		t.Fatalf("find: %v", err)
	}
	if conv.Title != "Octane 글 있어?" {
		t.Fatalf("title %q", conv.Title)
	}
}

func TestALongKoreanQuestionMakesATitleWithWholeCharacters(t *testing.T) {
	client, user := actingUser(t)
	scripted(client, "네.")
	q := "내가 저장한 글 중에서 라라벨 큐 재시도와 백오프 설정을 자세히 설명한 글이 있었는지 찾아줘"

	id := ask(t, client, q, "")

	conv, err := ai.Conversations().Find(client.Context(), ai.ConversationID(id), ai.OwnerFor(user.ID))
	if err != nil {
		t.Fatalf("find: %v", err)
	}
	if want := "내가 저장한 글 중에서 라라벨 큐 재시도와 백오프 설정을"; conv.Title != want || !utf8.ValidString(conv.Title) {
		t.Fatalf("title %q, want %q", conv.Title, want)
	}
}

func TestAFollowUpQuestionIsSentWithTheEarlierTurnsAndTheirToolResults(t *testing.T) {
	client, user := actingUser(t)
	ownBookmark(t, client, user, "Queues", "")
	fake := scripted(client, "Queues [#1]가 있어요.", aitest.Call("search_bookmarks", map[string]any{"query": "queue"}))
	id := ask(t, client, "큐 글?", "")

	fake.Respond(aitest.Text("그 글은 재시도를 다뤄요."))
	if got := ask(t, client, "그 글은 무슨 내용?", id); got != id {
		t.Fatalf("continued in %s, want %s", got, id)
	}

	requests := fake.Requests()
	got := fmt.Sprint(sent(requests[len(requests)-1]))
	want := fmt.Sprint([]string{
		"user: 큐 글?",
		"assistant: call search_bookmarks",
		"tool: result search_bookmarks",
		"assistant: Queues [#1]가 있어요.",
		"user: 그 글은 무슨 내용?",
	})
	if got != want {
		t.Fatalf("sent\n%s\nwant\n%s", got, want)
	}
}

func TestWithoutAConversationIDEveryQuestionStartsOver(t *testing.T) {
	client, _ := actingUser(t)
	aitest.New(client).RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) { return aitest.Text("네."), nil })

	if ask(t, client, "a", "") == ask(t, client, "b", "") {
		t.Fatal("two questions shared a conversation")
	}
}

func TestAnotherUsersConversationCannotBeContinued(t *testing.T) {
	client, _ := actingUser(t)
	fake := aitest.New(client).RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) { return aitest.Text("비밀은 [#7]."), nil })
	other := client.Create(factories.User)
	theirs := ask(t, client.ActingAs(&other), "비밀 글?", "")

	client.PostJSON("/api/ask", map[string]any{"question": "방금 뭐라고 했지?", "conversation_id": theirs}).
		AssertNotFound().
		AssertJSONPath("message", "대화를 찾을 수 없습니다. 새 대화로 다시 물어봐주세요")

	if n := len(fake.Requests()); n != 1 {
		t.Fatalf("the model was called %d times", n)
	}
}

func TestAnUnknownOrMalformedConversationIDIsRefused(t *testing.T) {
	client, _ := actingUser(t)
	fake := aitest.New(client)

	client.PostJSON("/api/ask", map[string]any{"question": "hi", "conversation_id": "0195f2a0-0000-7000-8000-000000000000"}).AssertNotFound()
	client.PostJSON("/api/ask", map[string]any{"question": "hi", "conversation_id": "nope"}).AssertUnprocessable()

	fake.AssertNothingPrompted()
}

func TestANullConversationIDStartsANewConversation(t *testing.T) {
	client, _ := actingUser(t)
	scripted(client, "네.")

	client.PostJSON("/api/ask", map[string]any{"question": "hi", "conversation_id": nil}).AssertOK()
}

func TestOnlyTheLatestMessagesAreSentBackToTheModel(t *testing.T) {
	client, _ := actingUser(t)
	fake := aitest.New(client).RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) { return aitest.Text("네."), nil })

	id := ""
	for i := range 12 {
		if i == 10 {
			client.Travel(time.Minute) // past the ten-a-minute limit
		}
		id = ask(t, client, fmt.Sprintf("q%d", i+1), id)
	}

	// Eleven earlier turns are 22 stored messages; the twelfth question goes out with the latest 20.
	requests := fake.Requests()
	last := sent(requests[len(requests)-1])
	if len(last) != agents.AskHistory+1 || last[0] != "user: q2" {
		t.Fatalf("sent %d messages starting %q", len(last), last[0])
	}
}
