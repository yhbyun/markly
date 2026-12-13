package commands

import (
	"context"
	"fmt"
	"time"

	"go.laravel.com/console"

	"app/actions"
)

type FailStuckScreenshots struct{}

func (*FailStuckScreenshots) Name() string { return "markly:fail-stuck-screenshots" }
func (*FailStuckScreenshots) Description() string {
	return "Mark screenshots pending for too long as failed"
}

func (*FailStuckScreenshots) Run(ctx context.Context, c *console.Console) error {
	count, err := actions.FailStuckScreenshots(ctx, 15*time.Minute)
	if err != nil {
		return err
	}
	c.Line(fmt.Sprintf("Marked %d stuck screenshot(s) failed.", count))

	return nil
}

type SweepThumbnails struct{}

func (*SweepThumbnails) Name() string        { return "markly:sweep-thumbnails" }
func (*SweepThumbnails) Description() string { return "Delete screenshot files no bookmark uses" }

func (*SweepThumbnails) Run(ctx context.Context, c *console.Console) error {
	count, err := actions.SweepThumbnails(ctx)
	if err != nil {
		return err
	}
	c.Line(fmt.Sprintf("Deleted %d unused screenshot(s).", count))

	return nil
}
