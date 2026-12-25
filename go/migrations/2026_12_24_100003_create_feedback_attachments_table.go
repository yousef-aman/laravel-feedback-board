package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func createFeedbackAttachmentsTable(ctx context.Context) error {
	return schema.Create(ctx, "feedback_attachments", func(table *schema.Blueprint) {
		table.ID()
		table.ForeignID("feedback_item_id").Index().Constrained().CascadeOnDelete()
		table.ForeignID("feedback_comment_id").Nullable().Index().Constrained().CascadeOnDelete()
		table.String("disk")
		table.String("path")
		table.String("original_name")
		table.String("mime").Nullable()
		table.BigInteger("size").Unsigned().Default(0)
		table.Timestamps()
	})
}
