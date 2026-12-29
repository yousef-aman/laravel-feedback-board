package migrations_test

import (
	"context"
	"slices"
	"strings"
	"testing"

	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/schema"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
	"github.com/yousef-aman/laravel-feedback-board/go/migrations"
)

// boardTables gives each table of the board to look.
func boardTables(t *testing.T, look func(ctx context.Context, table string) error) {
	t.Helper()
	ctx := testapp.New(t).Context()
	tables, err := schema.Tables(ctx)
	if err != nil {
		t.Fatal(err)
	}

	for _, table := range tables {
		if !strings.HasPrefix(table.Name, "feedback_") {
			continue
		}
		if err := look(ctx, table.Name); err != nil {
			t.Fatal(err)
		}
	}
}

func TestTheKeyOfAUserCanBeAsLongAsItsType(t *testing.T) {
	t.Parallel()
	users := 0
	boardTables(t, func(ctx context.Context, table string) error {
		columns, err := schema.Columns(ctx, table)
		for _, id := range columns {
			who, isKey := strings.CutSuffix(id.Name, "_id")
			kind := slices.IndexFunc(columns, func(column db.ColumnInfo) bool { return column.Name == who+"_type" })
			if !isKey || kind < 0 {
				continue
			}
			if users++; id.Type != columns[kind].Type {
				t.Errorf("%s.%s is a %s, want a %s", table, id.Name, id.Type, columns[kind].Type)
			}
		}

		return err
	})

	if users != 9 {
		t.Errorf("found %d users in the tables", users)
	}
}

func TestEveryReferenceHasAnIndex(t *testing.T) {
	t.Parallel()
	references := 0
	boardTables(t, func(ctx context.Context, table string) error {
		keys, err := schema.ForeignKeys(ctx, table)
		if err != nil {
			return err
		}
		indexes, err := schema.Indexes(ctx, table)
		for _, key := range keys {
			references++
			if !slices.ContainsFunc(indexes, func(index db.IndexInfo) bool { return index.Columns[0] == key.Columns[0] }) {
				t.Errorf("%s has no index for %s", table, key.Columns[0])
			}
		}

		return err
	})

	if references != 11 {
		t.Errorf("found %d references in the tables", references)
	}
}

// Version 0.2 had the first seven migrations.
func TestTheReportsOfAnOlderVersionStay(t *testing.T) {
	t.Parallel()
	ctx := testapp.NewIsolated(t).Context()
	run := func(migrate func(m db.Migrator) (int, error), list []db.Migration, want int) {
		t.Helper()
		if ran, err := migrate(db.Migrator{DB: db.From(ctx), Migrations: list}); err != nil || ran != want {
			t.Fatalf("%d migrations ran, want %d: %v", ran, want, err)
		}
	}
	insert := func(table string, row db.Values) {
		t.Helper()
		now := date.Now(ctx)
		row["created_at"], row["updated_at"] = now, now
		if err := db.Table(table).Insert(ctx, row); err != nil {
			t.Fatal(err)
		}
	}
	run(func(m db.Migrator) (int, error) { return m.Fresh(ctx) }, migrations.All[:7], 7)
	insert("feedback_items", db.Values{"title": "Save fails", "description": "In *all* tabs"})
	insert("feedback_comments", db.Values{"feedback_item_id": 1, "author_role": "ai", "body": "Cache", "is_internal": true})
	insert("feedback_attachments", db.Values{"feedback_item_id": 1, "disk": "local", "path": "a.png", "original_name": "a.png", "size": 9})

	run(func(m db.Migrator) (int, error) { return m.Migrate(ctx) }, migrations.All, len(migrations.All)-7)

	report, err := model.Query[models.Report]().With("comments", "attachments", "labels", "members", "checklists").First(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if report.Title != "Save fails" || report.Format() != models.FormatPlain || report.EditedAt != nil || report.DueOn != nil {
		t.Errorf("the report is %+v", report)
	}
	if len(report.Comments) != 1 || report.Comments[0].EditedAt != nil || len(report.Attachments) != 1 || report.Attachments[0].InlineKey != nil {
		t.Errorf("the report has %+v and %+v", report.Comments, report.Attachments)
	}
	if len(report.Labels)+len(report.Members)+len(report.Checklists) != 0 {
		t.Errorf("the report has a plan: %+v", report)
	}
}
