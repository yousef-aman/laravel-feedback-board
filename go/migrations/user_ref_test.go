package migrations_test

import (
	"slices"
	"strings"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/schema"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func TestTheKeyOfAUserCanBeAsLongAsItsType(t *testing.T) {
	t.Parallel()
	ctx := testapp.New(t).Context()
	tables, err := schema.Tables(ctx)
	if err != nil {
		t.Fatal(err)
	}

	users := 0
	for _, table := range tables {
		if !strings.HasPrefix(table.Name, "feedback_") {
			continue
		}
		columns, err := schema.Columns(ctx, table.Name)
		if err != nil {
			t.Fatal(err)
		}
		for _, id := range columns {
			who, isKey := strings.CutSuffix(id.Name, "_id")
			kind := slices.IndexFunc(columns, func(column db.ColumnInfo) bool { return column.Name == who+"_type" })
			if !isKey || kind < 0 {
				continue
			}
			if users++; id.Type != columns[kind].Type {
				t.Errorf("%s.%s is a %s, want a %s", table.Name, id.Name, id.Type, columns[kind].Type)
			}
		}
	}
	if users != 8 {
		t.Errorf("found %d users in the tables", users)
	}
}
