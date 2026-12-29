// Package asks answers questions from the signed-in user's own bookmarks.
package asks

import (
	"errors"
	"log/slog"
	"net/http"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"unicode/utf8"

	"go.laravel.com/ai"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"app/agents"
	"app/models"
	"app/support/aibudget"
)

type Question struct {
	Question string `json:"question"`
	// Empty for the first question; the id from the last answer to continue that conversation.
	ConversationID *string `json:"conversation_id"`
}

func (f *Question) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Question, rule.Required, rule.Max(500)),
		rule.Field(&f.ConversationID, rule.UUID),
	)
}

// Source is a bookmark the answer cites.
type Source struct {
	ID    int64  `json:"id"`
	Title string `json:"title"`
	URL   string `json:"url"`
}

// Store answers a question. The tools read the user from the request context, so they only
// ever see this user's bookmarks. Without a conversation id the question starts a conversation
// owned by the user; with one it continues it, and Conversation checks that the user owns it.
// A request that accepts text/event-stream gets the answer as it is written; see [stream].
func Store(r *web.Request) *web.Response {
	form, err := r.Validate[Question]()
	if err != nil {
		return web.Fail(err)
	}
	user := models.CurrentUser(r)
	if over, err := aibudget.Exceeded(r, user.ID); over || err != nil {
		if err != nil {
			return web.Fail(err)
		}
		return web.Abortf(http.StatusTooManyRequests, aibudget.Message)
	}
	var id ai.ConversationID
	if form.ConversationID != nil {
		id = ai.ConversationID(*form.ConversationID)
	}

	ask := agents.BookmarkAssistant.Prompt(form.Question).
		Conversation(id, ai.OwnerFromContext(r)).
		ConversationTitle(Title(form.Question))
	if strings.Contains(r.Header.Get("Accept"), "text/event-stream") {
		// Once the stream starts the status is 200, so the owner is checked before it.
		if id != "" {
			if _, err := ai.Conversations().Find(r, id, ai.OwnerFromContext(r)); err != nil {
				return conversationMissing(err)
			}
		}
		return stream(r, ask)
	}

	res, err := ask.Run(r)
	if notFound := (*ai.ConversationNotFoundError)(nil); errors.As(err, &notFound) {
		return conversationMissing(err)
	}
	if err != nil {
		slog.ErrorContext(r, "ask failed", "error", err)
		return web.Abortf(http.StatusBadGateway, failedMessage)
	}
	if err := aibudget.Record(r, user.ID, "ask", res.Usage, res.Model); err != nil {
		return web.Fail(err)
	}

	answer := strings.TrimSpace(res.Text)
	if answer == "" {
		// The model can end on a tool call or an empty turn; there is nothing to show.
		slog.WarnContext(r, "ask got an empty answer", "steps", len(res.Steps))
		return web.Abortf(http.StatusBadGateway, emptyMessage)
	}
	sources, err := Sources(r, user.ID, answer)
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(map[string]any{"answer": answer, "sources": sources, "conversation_id": res.ConversationID})
}

const (
	failedMessage = "AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요"
	emptyMessage  = "AI가 답을 마무리하지 못했습니다. 질문을 바꿔 다시 시도해주세요"
)

func conversationMissing(err error) *web.Response {
	if notFound := (*ai.ConversationNotFoundError)(nil); errors.As(err, &notFound) {
		return web.Abortf(http.StatusNotFound, "대화를 찾을 수 없습니다. 새 대화로 다시 물어봐주세요")
	}
	return web.Fail(err)
}

// stream answers with server-sent events: "tool" when the assistant starts a search, "delta"
// for each piece of text, then "done" with the whole answer, its sources and the conversation
// id, or "error". Text written before a tool call is thrown away, like the page does on a
// "tool" event, so the answer is what the model wrote after its last search.
func stream(r *web.Request, ask ai.Pending[string]) *web.Response {
	return web.EventStream{
		WithoutEndEvent: true,
		Stream: func(send func(web.Event) error) error {
			var answer strings.Builder
			var conversation ai.ConversationID
			for ev, err := range ask.Stream(r).Events() {
				if err != nil {
					slog.ErrorContext(r, "ask stream failed", "error", err)
					return send(web.Event{Name: "error", Data: map[string]string{"message": failedMessage}})
				}
				var out error
				switch ev.Kind {
				case ai.StreamEventTextDelta:
					answer.WriteString(ev.Delta)
					out = send(web.Event{Name: "delta", Data: map[string]string{"text": ev.Delta}})
				case ai.StreamEventToolCall:
					answer.Reset()
					name := ev.ToolName
					if ev.ToolCall != nil {
						name = ev.ToolCall.Name
					}
					out = send(web.Event{Name: "tool", Data: map[string]string{"name": name}})
				case ai.StreamEventFinish:
					if ev.Response != nil {
						conversation = ev.Response.ConversationID
						// The answer is already on the screen; a lost usage row is only logged.
						if err := aibudget.Record(r, models.CurrentUser(r).ID, "ask", ev.Response.Usage, ev.Response.Model); err != nil {
							slog.ErrorContext(r, "ask usage not saved", "error", err)
						}
					}
				}
				if out != nil {
					return out // the client went away
				}
			}

			text := strings.TrimSpace(answer.String())
			if text == "" {
				slog.WarnContext(r, "ask stream got an empty answer")
				return send(web.Event{Name: "error", Data: map[string]string{"message": emptyMessage}})
			}
			sources, err := Sources(r, models.CurrentUser(r).ID, text)
			if err != nil {
				return err
			}
			return send(web.Event{Name: "done", Data: map[string]any{"answer": text, "sources": sources, "conversation_id": conversation}})
		},
	}.Response()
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
func Sources(r *web.Request, userID int64, answer string) ([]Source, error) {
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

	found, err := model.Query[models.Bookmark]().Where("user_id", "=", userID).WhereIn("id", ids).Get(r)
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
