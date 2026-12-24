package commands

import (
	"context"

	"go.laravel.com/schedule"
)

// Production runs `laravel schedule:run` every minute from cron; locally, `laravel schedule:work`...
func Schedule(ctx context.Context, s *schedule.Schedule) {
	s.Command("markly:fail-stuck-screenshots").EveryTenMinutes().WithoutOverlapping()
	s.Command("markly:sweep-thumbnails").Daily().WithoutOverlapping()
	s.Command("queue:flush --hours=168").Daily()
}
