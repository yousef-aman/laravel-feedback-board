// Package migrations creates the tables of the feedback board.
package migrations

import "go.laravel.com/db"

// All lists the package's migrations.
var All = []db.Migration{
	{Name: "2026_12_24_100001_create_feedback_items_table", Run: createFeedbackItemsTable},
	{Name: "2026_12_24_100002_create_feedback_comments_table", Run: createFeedbackCommentsTable},
	{Name: "2026_12_24_100003_create_feedback_attachments_table", Run: createFeedbackAttachmentsTable},
	{Name: "2026_12_24_100004_create_feedback_activities_table", Run: createFeedbackActivitiesTable},
	{Name: "2026_12_24_100005_create_feedback_reads_table", Run: createFeedbackReadsTable},
	{Name: "2026_12_24_100006_create_feedback_agent_keys_table", Run: createFeedbackAgentKeysTable},
	{Name: "2026_12_24_100007_create_feedback_prepared_replies_table", Run: createFeedbackPreparedRepliesTable},
	{Name: "2026_12_29_100001_add_text_columns_to_feedback_tables", Run: addTextColumnsToFeedbackTables},
	{Name: "2026_12_29_100002_create_feedback_plan_tables", Run: createFeedbackPlanTables},
}
