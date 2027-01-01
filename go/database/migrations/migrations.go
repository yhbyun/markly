package migrations

import (
	"go.laravel.com/ai"
	"go.laravel.com/db"
)

var All = []db.Migration{
	{Name: "0001_01_01_000000_create_users_table", Run: createUsersTable},
	{Name: "0001_01_01_000001_create_cache_table", Run: createCacheTable},
	{Name: "0001_01_01_000002_create_jobs_table", Run: createJobsTable},
	{Name: "2026_12_14_000001_create_bookmarks_table", Run: createBookmarksTable},
	{Name: "2026_12_27_000001_add_summary_to_bookmarks_table", Run: addSummaryToBookmarksTable},
	{Name: "2026_12_29_000001_add_ai_analysis_to_bookmarks_table", Run: addAIAnalysisToBookmarksTable},
	{Name: "2026_12_30_000001_create_ai_tables", Run: ai.CreateTables},
	{Name: "2026_12_31_000001_create_ai_usages_table", Run: createAIUsagesTable},
	{Name: "2027_01_02_000001_add_weekly_digest_to_users_table", Run: addWeeklyDigestToUsersTable},
	{Name: "2027_01_03_000001_add_slack_webhook_url_to_users_table", Run: addSlackWebhookURLToUsersTable},
	{Name: "2027_01_04_000001_add_embedding_to_bookmarks_table", Run: addEmbeddingToBookmarksTable},
}
