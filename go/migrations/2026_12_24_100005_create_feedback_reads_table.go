package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func createFeedbackReadsTable(ctx context.Context) error {
	return schema.Create(ctx, "feedback_reads", func(table *schema.Blueprint) {
		table.ID()
		// NULL is the developer's first visit to the board.
		table.ForeignID("feedback_item_id").Nullable().Index().Constrained().CascadeOnDelete()
		userRef(table, "reader")
		table.Timestamp("read_at")

		table.Unique("reader_type", "reader_id", "feedback_item_id").Name("feedback_reads_reader_item_unique")
	})
}
