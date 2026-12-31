package jobs

import (
	"context"
	"log/slog"
	"maps"
	"time"

	"go.laravel.com/ai"
	"go.laravel.com/auth"
	"go.laravel.com/broadcast"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/queue"

	"app/events"
	"app/models"
	"app/support/answers"
)

// AnswerQuestion writes an answer in a worker and sends it to the asker's channel piece by piece,
// as the request-held stream does with server-sent events. Every tab of the user gets the
// events; the one that asked picks its own by the ask id it chose.
type AnswerQuestion struct {
	UserID         int64
	Question       string
	ConversationID string
	AskID          string
}

func (AnswerQuestion) JobOptions() queue.Options {
	// A second try would bill the model again and repeat text the page already showed.
	return queue.Options{Queue: "asks", Tries: 1, Timeout: 90 * time.Second}
}

func (j AnswerQuestion) Handle(ctx context.Context) error {
	user, err := model.Find[models.User](ctx, j.UserID)
	if db.IsNotFound(err) {
		return nil
	}
	if err != nil {
		return err
	}
	// The tools and the conversation read the user from the context, as they do in a request.
	ctx = auth.WithUser(ctx, &user)

	ask := answers.Prompt(ctx, j.Question, ai.ConversationID(j.ConversationID))
	return answers.Stream(ctx, ask, func(name string, data any) error {
		if done, ok := data.(map[string]any); ok && name == "done" {
			// Reverb refuses a publish over 10 KB, and a long Korean answer, escaped to JSON, can
			// pass that. The page already has the text from the deltas.
			delete(done, "answer")
		}
		j.send(ctx, name, data)
		return nil
	})
}

func (j AnswerQuestion) Failed(ctx context.Context, err error) error {
	j.send(ctx, "error", map[string]string{"message": answers.FailedMessage})
	return nil
}

// send publishes at once, not through the queue: each piece would otherwise wait for a worker,
// and the pieces could arrive out of order. A piece that can't be sent is lost; the answer goes on.
func (j AnswerQuestion) send(ctx context.Context, name string, data any) {
	payload := map[string]any{"ask_id": j.AskID, "type": name}
	switch d := data.(type) {
	case map[string]string:
		for k, v := range d {
			payload[k] = v
		}
	case map[string]any:
		maps.Copy(payload, d)
	}
	if err := broadcast.SendNow(ctx, events.UserChannel(j.UserID), "AskUpdate", payload); err != nil {
		slog.ErrorContext(ctx, "ask update not sent", "ask", j.AskID, "error", err)
	}
}
