package feature_test

import (
	"errors"
	"fmt"
	"strings"
	"testing"

	"go.laravel.com/aitest"
	"go.laravel.com/broadcast"
	"go.laravel.com/broadcasttest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/queuetest"

	"app/database/factories"
	"app/jobs"
	"app/models"
)

const askID = "0b5f6a1e-3c2d-4e8f-9a7b-1c2d3e4f5a6b"

// askFakes keeps one broadcast fake per test client: a second broadcasttest.New fails the test.
var askFakes = map[*laraveltest.Client]*broadcasttest.Fake{}

// answerQueued runs the job as a worker would and returns the AskUpdate payloads it sent.
func answerQueued(t *testing.T, client *laraveltest.Client, user models.User, conversation string) []map[string]any {
	t.Helper()
	broadcasts, ok := askFakes[client]
	if !ok {
		broadcasts = broadcasttest.New(client)
		askFakes[client] = broadcasts
	}
	before := len(broadcasts.Named("AskUpdate"))
	client.Attempt(jobs.AnswerQuestion{UserID: user.ID, Question: "Octane 글?", ConversationID: conversation, AskID: askID}).AssertSucceeded()

	var sent []map[string]any
	for _, b := range broadcasts.Named("AskUpdate")[before:] {
		if b.Queued || b.Channels[0] != broadcast.Private(fmt.Sprintf("users.%d", user.ID)) {
			t.Fatalf("sent %+v", b)
		}
		sent = append(sent, b.Payload())
	}
	if len(sent) == 0 {
		t.Fatal("nothing sent")
	}
	return sent
}

func TestAQueuedAskAnswers202AndQueuesTheAnswerOnTheAsksQueue(t *testing.T) {
	client, user := actingUser(t)
	queued := queuetest.New(client)

	client.PostJSON("/api/ask/queued", map[string]any{"question": "Octane 글?", "ask_id": askID}).
		AssertStatus(202).AssertJSONPath("ask_id", askID)

	queued.AssertPushed(func(job queuetest.Job[jobs.AnswerQuestion]) bool {
		return job.Queue == "asks" && job.Job.AskID == askID && job.Job.UserID == user.ID && job.Job.ConversationID == ""
	})
}

func TestAQueuedAskWithBadInputOrAnotherUsersConversationQueuesNothing(t *testing.T) {
	client, _ := actingUser(t)
	queued := queuetest.New(client)

	client.PostJSON("/api/ask/queued", map[string]any{"question": "Octane 글?"}).AssertStatus(422)
	client.PostJSON("/api/ask/queued", map[string]any{"question": "x", "ask_id": "nope"}).AssertStatus(422)
	client.PostJSON("/api/ask/queued", map[string]any{"question": "x", "ask_id": askID, "conversation_id": askID}).AssertNotFound()

	queued.AssertNothingPushed()
}

func TestTheWorkerSendsDeltasThenDoneWithoutTheText(t *testing.T) {
	client, user := actingUser(t)
	octane := client.Create(factories.Bookmark.For(user), func(b *models.Bookmark) { b.Title = "Octane"; b.URL = "https://laravel.com/docs/octane" })
	answer := fmt.Sprintf("Octane은 [#%d]에 있어요.", octane.ID)
	scripted(client, answer)

	sent := answerQueued(t, client, user, "")

	var text strings.Builder
	for _, p := range sent {
		if p["ask_id"] != askID {
			t.Fatalf("ask id %+v", p)
		}
		if p["type"] == "delta" {
			text.WriteString(p["text"].(string))
		}
	}
	done := sent[len(sent)-1]
	if _, has := done["answer"]; text.String() != answer || done["type"] != "done" || has || done["conversation_id"] == "" {
		t.Fatalf("deltas %q, done %+v", text.String(), done)
	}
	if sources := done["sources"].([]any); len(sources) != 1 || sources[0].(map[string]any)["title"] != "Octane" {
		t.Fatalf("sources %+v", done["sources"])
	}
}

func TestAQueuedSearchGoesOutAsAToolEvent(t *testing.T) {
	client, user := actingUser(t)
	scripted(client, "없어요.", aitest.Call("search_bookmarks", map[string]any{"query": "octane"}))

	sent := answerQueued(t, client, user, "")

	if sent[0]["type"] != "tool" || sent[0]["name"] != "search_bookmarks" || sent[len(sent)-1]["type"] != "done" {
		t.Fatalf("sent %+v", sent)
	}
}

func TestAQueuedAnswerContinuesTheConversation(t *testing.T) {
	client, user := actingUser(t)
	aitest.New(client).RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) { return aitest.Text("네."), nil })

	first := answerQueued(t, client, user, "")
	id := first[len(first)-1]["conversation_id"].(string)
	second := answerQueued(t, client, user, id)

	if second[len(second)-1]["conversation_id"] != id {
		t.Fatalf("first %s, second %+v", id, second[len(second)-1])
	}
}

func TestAQueuedModelFailureEndsWithAnErrorEvent(t *testing.T) {
	client, user := actingUser(t)
	aitest.New(client).Respond(aitest.Fail(errors.New("down")))

	sent := answerQueued(t, client, user, "")

	if last := sent[len(sent)-1]; last["type"] != "error" || last["message"] != "AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요" {
		t.Fatalf("last %+v", last)
	}
}

func TestAJobThatDiesTellsThePage(t *testing.T) {
	client, user := actingUser(t)
	broadcasts := broadcasttest.New(client)

	if err := (jobs.AnswerQuestion{UserID: user.ID, AskID: askID}).Failed(client.Context(), errors.New("timed out")); err != nil {
		t.Fatal(err)
	}

	if sent := broadcasts.Named("AskUpdate"); len(sent) != 1 || sent[0].Payload()["type"] != "error" {
		t.Fatalf("sent %+v", sent)
	}
}
