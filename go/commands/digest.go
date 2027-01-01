package commands

import (
	"context"
	"fmt"
	"time"

	"go.laravel.com/console"
	"go.laravel.com/date"
	"go.laravel.com/model"
	"go.laravel.com/notification"

	"app/models"
	"app/notifications"
)

// SendWeeklyDigests queues a digest for every user who wants one and saved something in the last
// week. A week with nothing saved sends nothing.
type SendWeeklyDigests struct{}

func (*SendWeeklyDigests) Name() string        { return "markly:send-digests" }
func (*SendWeeklyDigests) Description() string { return "Queue the weekly digest mail" }

func (*SendWeeklyDigests) Run(ctx context.Context, c *console.Console) error {
	since := date.Now(ctx).Add(-7 * 24 * time.Hour)
	count := 0

	users := model.Query[models.User]().
		Where("weekly_digest", "=", true).
		WhereRelation("bookmarks", "created_at", ">=", since)
	for user, err := range users.LazyByID(ctx, 100) {
		if err != nil {
			return err
		}
		recent := model.Query[models.Bookmark]().Where("user_id", "=", user.ID).Where("created_at", ">=", since)
		total, err := recent.Count(ctx)
		if err != nil {
			return err
		}
		bookmarks, err := recent.OrderByDesc("id").Limit(notifications.DigestShown).Get(ctx)
		if err != nil {
			return err
		}
		digest := notifications.WeeklyDigest{Bookmarks: bookmarks, Total: total}
		if err := notification.Queue(ctx, digest, &user); err != nil {
			return err
		}
		count++
	}
	c.Line(fmt.Sprintf("Queued %d digest(s).", count))

	return nil
}
