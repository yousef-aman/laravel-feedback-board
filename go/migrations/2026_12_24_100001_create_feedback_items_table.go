package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func createFeedbackItemsTable(ctx context.Context) error {
	return schema.Create(ctx, "feedback_items", func(table *schema.Blueprint) {
		table.ID()
		table.String("project").Default("default").Index()
		nullableUserRef(table, "reporter")
		table.String("reporter_name").Nullable()
		table.String("reporter_email").Nullable()
		table.String("title")
		table.Text("description").Nullable()
		table.String("type").Default("bug")
		table.String("status").Default("new").Index()
		table.String("priority").Nullable()
		nullableUserRef(table, "assignee")
		table.JSON("meta").Nullable()
		table.JSON("external_refs").Nullable()
		table.JSON("ai_state").Nullable()
		table.Timestamp("resolved_at").Nullable()
		table.Timestamp("reporter_read_at").Nullable()
		table.Timestamp("reporter_activity_at").Nullable()
		table.String("reporter_answer").Length(16).Nullable()
		table.Timestamp("reporter_answered_at").Nullable()
		table.BigInteger("board_position").Nullable()
		table.Timestamps()

		table.Index("reporter_type", "reporter_id")
		table.Index("assignee_type", "assignee_id")
	})
}
