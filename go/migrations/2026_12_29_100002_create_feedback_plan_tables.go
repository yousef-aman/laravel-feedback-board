package migrations

import (
	"context"

	"go.laravel.com/schema"
)

func createFeedbackPlanTables(ctx context.Context) error {
	err := schema.Create(ctx, "feedback_labels", func(table *schema.Blueprint) {
		table.ID()
		table.String("name").Length(50)
		table.String("color").Length(16)
		table.Timestamps()
	})
	if err != nil {
		return err
	}
	err = schema.Create(ctx, "feedback_item_label", func(table *schema.Blueprint) {
		table.ForeignID("feedback_item_id").Constrained().CascadeOnDelete()
		table.ForeignID("feedback_label_id").Index().Constrained().CascadeOnDelete()

		table.Primary("feedback_item_id", "feedback_label_id")
	})
	if err != nil {
		return err
	}
	err = schema.Create(ctx, "feedback_item_members", func(table *schema.Blueprint) {
		table.ID()
		table.ForeignID("feedback_item_id").Constrained().CascadeOnDelete()
		userRef(table, "member")

		table.Unique("feedback_item_id", "member_type", "member_id").Name("feedback_item_members_unique")
	})
	if err != nil {
		return err
	}
	err = schema.Create(ctx, "feedback_checklists", func(table *schema.Blueprint) {
		table.ID()
		table.ForeignID("feedback_item_id").Index().Constrained().CascadeOnDelete()
		table.String("title").Length(120)
		table.Timestamps()
	})
	if err != nil {
		return err
	}
	err = schema.Create(ctx, "feedback_tasks", func(table *schema.Blueprint) {
		table.ID()
		table.ForeignID("feedback_checklist_id").Index().Constrained().CascadeOnDelete()
		table.String("text").Length(500)
		table.Boolean("done").Default(false)
		table.Integer("position").Unsigned()
		table.Timestamps()
	})
	if err != nil {
		return err
	}

	return schema.Alter(ctx, "feedback_items", func(table *schema.Blueprint) {
		table.Date("due_on").Nullable()
	})
}
