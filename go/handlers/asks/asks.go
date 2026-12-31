// Package asks answers questions from the signed-in user's own bookmarks.
package asks

import (
	"errors"
	"log/slog"
	"net/http"
	"strings"

	"go.laravel.com/ai"
	"go.laravel.com/queue"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"app/jobs"
	"app/models"
	"app/support/aibudget"
	"app/support/answers"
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

	ask := answers.Prompt(r, form.Question, id)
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
		return web.Abortf(http.StatusBadGateway, answers.FailedMessage)
	}
	if err := aibudget.Record(r, user.ID, "ask", res.Usage, res.Model); err != nil {
		return web.Fail(err)
	}

	answer := strings.TrimSpace(res.Text)
	if answer == "" {
		// The model can end on a tool call or an empty turn; there is nothing to show.
		slog.WarnContext(r, "ask got an empty answer", "steps", len(res.Steps))
		return web.Abortf(http.StatusBadGateway, answers.EmptyMessage)
	}
	sources, err := answers.Sources(r, user.ID, answer)
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(map[string]any{"answer": answer, "sources": sources, "conversation_id": res.ConversationID})
}

// QueuedQuestion is a question answered by a queue worker over the user's channel.
type QueuedQuestion struct {
	Question
	// Chosen by the page, which listens for it before it asks.
	AskID string `json:"ask_id"`
}

func (f *QueuedQuestion) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Question.Question, rule.Required, rule.Max(500)),
		rule.Field(&f.ConversationID, rule.UUID),
		rule.Field(&f.AskID, rule.Required, rule.UUID),
	)
}

// Queue checks the question like Store, queues [jobs.AnswerQuestion] and answers 202. The worker
// broadcasts the same events as [stream] on the user's channel.
func Queue(r *web.Request) *web.Response {
	form, err := r.Validate[QueuedQuestion]()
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
		if _, err := ai.Conversations().Find(r, id, ai.OwnerFromContext(r)); err != nil {
			return conversationMissing(err)
		}
	}

	if _, err := queue.Dispatch(r, jobs.AnswerQuestion{UserID: user.ID, Question: form.Question.Question, ConversationID: string(id), AskID: form.AskID}); err != nil {
		return web.Fail(err)
	}

	return web.JSON(map[string]string{"ask_id": form.AskID}).WithStatus(http.StatusAccepted)
}

func conversationMissing(err error) *web.Response {
	if notFound := (*ai.ConversationNotFoundError)(nil); errors.As(err, &notFound) {
		return web.Abortf(http.StatusNotFound, "대화를 찾을 수 없습니다. 새 대화로 다시 물어봐주세요")
	}
	return web.Fail(err)
}

// stream answers with server-sent events, written while the request is held open; see
// [answers.Stream] for the events.
func stream(r *web.Request, ask ai.Pending[string]) *web.Response {
	return web.EventStream{
		WithoutEndEvent: true,
		Stream: func(send func(web.Event) error) error {
			return answers.Stream(r, ask, func(name string, data any) error {
				return send(web.Event{Name: name, Data: data})
			})
		},
	}.Response()
}
