// Package answers writes an answer from the user's bookmarks as a series of events, for
// whichever transport carries them: server-sent events in the request, or broadcasts from a
// queued job.
package answers

import (
	"context"
	"log/slog"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"unicode/utf8"

	"go.laravel.com/ai"
	"go.laravel.com/model"

	"app/agents"
	"app/models"
	"app/support/aibudget"
)

const (
	FailedMessage = "AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요"
	EmptyMessage  = "AI가 답을 마무리하지 못했습니다. 질문을 바꿔 다시 시도해주세요"
)

// Source is a bookmark the answer cites.
type Source struct {
	ID    int64  `json:"id"`
	Title string `json:"title"`
	URL   string `json:"url"`
}

// Prompt is the question for the assistant, starting a conversation owned by the user in ctx
// or continuing id. The tools read the user from ctx too, so they only see that user's bookmarks.
func Prompt(ctx context.Context, question string, id ai.ConversationID) ai.Pending[string] {
	return agents.BookmarkAssistant.Prompt(question).
		Conversation(id, ai.OwnerFromContext(ctx)).
		ConversationTitle(Title(question))
}

// Stream runs ask and emits "tool" when the assistant starts a search, "delta" for each piece of
// text, then "done" with the whole answer, its sources and the conversation id, or "error". Text
// written before a tool call is thrown away, like the page does on a "tool" event, so the answer
// is what the model wrote after its last search. An error from emit stops the answer.
func Stream(ctx context.Context, ask ai.Pending[string], emit func(name string, data any) error) error {
	var answer strings.Builder
	var conversation ai.ConversationID
	for ev, err := range ask.Stream(ctx).Events() {
		if err != nil {
			slog.ErrorContext(ctx, "ask stream failed", "error", err)
			return emit("error", map[string]string{"message": FailedMessage})
		}
		var out error
		switch ev.Kind {
		case ai.StreamEventTextDelta:
			answer.WriteString(ev.Delta)
			out = emit("delta", map[string]string{"text": ev.Delta})
		case ai.StreamEventToolCall:
			answer.Reset()
			name := ev.ToolName
			if ev.ToolCall != nil {
				name = ev.ToolCall.Name
			}
			out = emit("tool", map[string]string{"name": name})
		case ai.StreamEventFinish:
			if ev.Response != nil {
				conversation = ev.Response.ConversationID
				// The answer is already on the screen; a lost usage row is only logged.
				if err := aibudget.Record(ctx, models.CurrentUser(ctx).ID, "ask", ev.Response.Usage, ev.Response.Model); err != nil {
					slog.ErrorContext(ctx, "ask usage not saved", "error", err)
				}
			}
		}
		if out != nil {
			return out // the client went away, or the event couldn't be sent
		}
	}

	text := strings.TrimSpace(answer.String())
	if text == "" {
		slog.WarnContext(ctx, "ask stream got an empty answer")
		return emit("error", map[string]string{"message": EmptyMessage})
	}
	sources, err := Sources(ctx, models.CurrentUser(ctx).ID, text)
	if err != nil {
		return err
	}
	return emit("done", map[string]any{"answer": text, "sources": sources, "conversation_id": conversation})
}

// Title is the question cut to 80 bytes for a new conversation's title. The framework's own
// default cuts at byte 80 too, but can split a Korean character in half; this backs up to the
// last whole character.
func Title(question string) string {
	s := strings.TrimSpace(question)
	if i := strings.IndexByte(s, '\n'); i >= 0 {
		s = strings.TrimSpace(s[:i])
	}
	if len(s) <= 80 {
		return s
	}
	cut := 80
	for cut > 0 && !utf8.RuneStart(s[cut]) {
		cut--
	}
	return strings.TrimSpace(s[:cut])
}

var citation = regexp.MustCompile(`\[#(\d+)\]`)

// Sources returns the bookmarks the answer cites as [#id], in the order it cites them. Ids are
// looked up among the user's own bookmarks again, so an id the model made up turns into nothing.
func Sources(ctx context.Context, userID int64, answer string) ([]Source, error) {
	var ids []int64
	for _, m := range citation.FindAllStringSubmatch(answer, -1) {
		id, err := strconv.ParseInt(m[1], 10, 64)
		if err == nil && !slices.Contains(ids, id) {
			ids = append(ids, id)
		}
	}
	sources := []Source{}
	if len(ids) == 0 {
		return sources, nil
	}

	found, err := model.Query[models.Bookmark]().Where("user_id", "=", userID).WhereIn("id", ids).Get(ctx)
	if err != nil {
		return nil, err
	}
	for _, id := range ids {
		if i := slices.IndexFunc(found, func(b models.Bookmark) bool { return b.ID == id }); i >= 0 {
			sources = append(sources, Source{ID: id, Title: found[i].Title, URL: found[i].URL})
		}
	}
	return sources, nil
}
