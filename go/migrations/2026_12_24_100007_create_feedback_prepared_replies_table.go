package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func createFeedbackPreparedRepliesTable(ctx context.Context) error {
	return schema.Create(ctx, "feedback_prepared_replies", func(table *schema.Blueprint) {
		table.ID()
		table.ForeignID("feedback_item_id").Constrained().Name("feedback_prepared_replies_item_foreign").CascadeOnDelete()
		table.String("outcome").Length(16)
		table.Text("body")
		table.String("state").Length(16)
		table.String("commit_sha").Length(64).Nullable()
		table.BigInteger("agent_key_id").Unsigned().Nullable()
		table.String("agent_key_name").Length(60)
		userRef(table, "prepared_by")
		nullableUserRef(table, "approved_by")
		table.String("approved_via").Length(16).Nullable()
		table.Timestamp("approved_at").Nullable()
		table.String("sent_via").Length(16).Nullable()
		table.Timestamp("sent_at").Nullable()
		table.BigInteger("feedback_comment_id").Unsigned().Nullable()
		table.String("image_disk").Nullable()
		table.String("image_path").Nullable()
		table.String("image_name").Nullable()
		table.String("image_mime").Nullable()
		table.Integer("image_size").Unsigned().Nullable()
		table.Char("upload_token_hash").Length(64).Nullable()
		table.Timestamp("upload_expires_at").Nullable()
		table.Timestamps()

		// The default names are longer than MySQL allows.
		table.Index("feedback_item_id", "state").Name("feedback_prepared_replies_item_state_index")
		table.Index("prepared_by_type", "prepared_by_id").Name("feedback_prepared_replies_prepared_by_index")
		table.Index("approved_by_type", "approved_by_id").Name("feedback_prepared_replies_approved_by_index")
	})
}
