package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func createFeedbackAgentKeysTable(ctx context.Context) error {
	return schema.Create(ctx, "feedback_agent_keys", func(table *schema.Blueprint) {
		table.ID()
		userRef(table, "owner")
		table.String("name").Length(60)
		table.Char("key_hash").Length(64).Unique()
		table.Timestamp("last_used_at").Nullable()
		table.String("level").Length(16).Default("notes")
		table.Timestamps()

		table.Index("owner_type", "owner_id")
	})
}
