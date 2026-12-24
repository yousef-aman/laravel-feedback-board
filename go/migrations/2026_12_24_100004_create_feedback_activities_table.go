package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func createFeedbackActivitiesTable(ctx context.Context) error {
	return schema.Create(ctx, "feedback_activities", func(table *schema.Blueprint) {
		table.ID()
		table.ForeignID("feedback_item_id").Index().Constrained().CascadeOnDelete()
		nullableUserRef(table, "actor")
		table.String("action")
		table.String("from_status").Nullable()
		table.String("to_status").Nullable()
		table.JSON("properties").Nullable()
		table.Timestamp("created_at").Nullable()

		table.Index("actor_type", "actor_id")
	})
}
