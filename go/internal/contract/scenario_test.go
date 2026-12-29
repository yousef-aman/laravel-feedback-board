package contract_test

import (
	"context"
	"slices"
	"testing"

	"go.laravel.com/db"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/contract"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// The recordings can only show what the scenario holds.
func TestTheScenarioHasOneOfEverything(t *testing.T) {
	client := contract.Start(t).Client

	assertAll(t, client.Context(), "feedback_items", "type", models.Types)
	assertAll(t, client.Context(), "feedback_items", "status", models.Statuses)
	assertAll(t, client.Context(), "feedback_items", "reporter_answer", []models.Answer{models.AnswerFixed, models.AnswerNotFixed})
	assertAll(t, client.Context(), "feedback_comments", "author_role", []models.Role{models.RoleReporter, models.RoleDeveloper, models.RoleAI})
	assertAll(t, client.Context(), "feedback_activities", "action", []models.Action{
		models.ActionCreated, models.ActionStatusChanged, models.ActionReplied, models.ActionAssigned, models.ActionPriorityChanged,
		models.ActionTypeChanged, models.ActionDueChanged, models.ActionMemberAdded, models.ActionMemberRemoved, models.ActionReporterConfirmed, models.ActionReporterReopened,
	})
	assertAll(t, client.Context(), "feedback_agent_keys", "level", models.Levels)
	assertAll(t, client.Context(), "feedback_prepared_replies", "state", []models.ReplyState{models.ReplyDraft, models.ReplyApproved, models.ReplySent})
	client.AssertDatabaseHas("feedback_reads", db.Values{"feedback_item_id": nil})
	client.AssertDatabaseHas("feedback_items", db.Values{"description_format": models.FormatMarkdown})
	client.AssertDatabaseHas("feedback_comments", db.Values{"body_format": models.FormatMarkdown})
	client.AssertDatabaseHas("feedback_tasks", db.Values{"done": true})
}

func TestEveryFileOfTheScenarioIsOnItsDisk(t *testing.T) {
	client := contract.Start(t).Client

	files, err := db.Table("feedback_attachments").Pluck[string](client.Context(), "path")
	if err != nil {
		t.Fatal(err)
	}
	images, err := db.Table("feedback_prepared_replies").WhereNotNull("image_path").Pluck[string](client.Context(), "image_path")
	if err != nil {
		t.Fatal(err)
	}
	if len(files) == 0 || len(images) == 0 {
		t.Fatalf("the scenario has %d attachments and %d prepared images", len(files), len(images))
	}
	for _, file := range slices.Concat(files, images) {
		client.Disk("local").AssertExists(file)
	}
}

func assertAll[T ~string](t *testing.T, ctx context.Context, table, column string, want []T) {
	t.Helper()
	found, err := db.Table(table).Distinct().Pluck[*T](ctx, column)
	if err != nil {
		t.Fatal(err)
	}
	for _, value := range want {
		if !slices.ContainsFunc(found, func(have *T) bool { return have != nil && *have == value }) {
			t.Errorf("no row of %s has the %s %s", table, column, value)
		}
	}
}
