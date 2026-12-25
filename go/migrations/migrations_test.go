package migrations_test

import (
	"context"
	"slices"
	"strings"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/schema"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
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

	if users != 8 {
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

	if references != 6 {
		t.Errorf("found %d references in the tables", references)
	}
}
