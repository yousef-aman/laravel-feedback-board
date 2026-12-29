package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func addTextColumnsToFeedbackTables(ctx context.Context) error {
	err := schema.Alter(ctx, "feedback_items", func(table *schema.Blueprint) {
		// NULL is a plain text.
		table.String("description_format").Length(16).Nullable()
		table.Timestamp("edited_at").Nullable()
	})
	if err != nil {
		return err
	}
	err = schema.Alter(ctx, "feedback_comments", func(table *schema.Blueprint) {
		table.String("body_format").Length(16).Nullable()
		table.Timestamp("edited_at").Nullable()
	})
	if err != nil {
		return err
	}

	return schema.Alter(ctx, "feedback_attachments", func(table *schema.Blueprint) {
		table.String("inline_key").Length(32).Nullable()
	})
}
