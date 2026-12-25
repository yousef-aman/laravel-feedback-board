package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func createFeedbackCommentsTable(ctx context.Context) error {
	return schema.Create(ctx, "feedback_comments", func(table *schema.Blueprint) {
		table.ID()
		table.ForeignID("feedback_item_id").Constrained().CascadeOnDelete()
		nullableUserRef(table, "author")
		table.String("author_role").Default("developer")
		table.Text("body")
		table.Boolean("is_internal").Default(false).Index()
		table.Timestamps()

		table.Index("author_type", "author_id")
		table.Index("feedback_item_id", "is_internal", "created_at").Name("feedback_comments_unread_index")
	})
}
