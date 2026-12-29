// Package aibudget records the tokens each model run uses and caps them per user. Each user may
// spend Services.AITokensPerDay tokens in any 24 hours. The check runs before a model call, so
// the run that crosses the line still finishes: the budget can be overshot by one question or
// one analysis, never more.
package aibudget

import (
	"context"
	"time"

	"go.laravel.com/ai"
	"go.laravel.com/date"
	"go.laravel.com/db"

	"app/services"
)

// Message is what the user sees when the budget is used up.
const Message = "최근 24시간 동안 쓸 수 있는 AI 사용량을 다 썼습니다. 나중에 다시 시도해주세요"

// Summary is the usage line under the ask form.
type Summary struct {
	Used  int64 `json:"used"`
	Limit int64 `json:"limit"`
}

// Limit is the number of tokens a user may spend in 24 hours.
func Limit(ctx context.Context) int64 {
	return int64(services.From(ctx).AITokensPerDay)
}

// Used is the input plus output tokens of the user's runs in the last 24 hours.
func Used(ctx context.Context, userID int64) (int64, error) {
	since := date.Now(ctx).Add(-24 * time.Hour)
	recent := func() *db.Query {
		return db.Table("ai_usages").Where("user_id", "=", userID).Where("created_at", ">", since)
	}
	in, err := recent().Sum[int64](ctx, "input_tokens")
	if err != nil {
		return 0, err
	}
	out, err := recent().Sum[int64](ctx, "output_tokens")
	if err != nil {
		return 0, err
	}
	return in + out, nil
}

// Exceeded reports whether the user has no budget left.
func Exceeded(ctx context.Context, userID int64) (bool, error) {
	used, err := Used(ctx, userID)
	return used >= Limit(ctx), err
}

// Record stores one run's tokens. Usage covers every step of the run: each tool round trip
// sends the whole history again.
func Record(ctx context.Context, userID int64, feature string, usage ai.Usage, model string) error {
	return db.Table("ai_usages").Insert(ctx, db.Values{
		"user_id":       userID,
		"feature":       feature,
		"model":         model,
		"input_tokens":  usage.InputTokens,
		"output_tokens": usage.OutputTokens,
		"created_at":    date.Now(ctx),
	})
}

// Of is the usage summary for the user.
func Of(ctx context.Context, userID int64) (Summary, error) {
	used, err := Used(ctx, userID)
	return Summary{Used: used, Limit: Limit(ctx)}, err
}
