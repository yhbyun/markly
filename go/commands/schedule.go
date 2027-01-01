package commands

import (
	"context"
	"time"

	"go.laravel.com/schedule"
)

// Production runs the built binary's `schedule:run` (`./app schedule:run`) every minute from cron; locally,
// `laravel schedule:work`...
func Schedule(ctx context.Context, s *schedule.Schedule) {
	// The overlap lock outlives a crashed run for 24 hours unless given a shorter time...
	s.Command("markly:fail-stuck-screenshots").EveryTenMinutes().WithoutOverlappingFor(10 * time.Minute)
	s.Command("markly:sweep-thumbnails").Daily().WithoutOverlappingFor(time.Hour)
	s.Command("queue:flush --hours=168").Daily()
	// The scheduler counts in UTC: Monday 00:00 UTC is 09:00 in Seoul.
	s.Command("markly:send-digests").WeeklyOn(time.Monday, "00:00").WithoutOverlappingFor(time.Hour)
}
