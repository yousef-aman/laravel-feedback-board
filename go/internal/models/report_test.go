package models_test

import (
	"testing"

	"go.laravel.com/db"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

func TestAnEmptyMetaMayBeAList(t *testing.T) {
	for stored, want := range map[string]models.Meta{
		`[]`:                       {},
		`{}`:                       {},
		`{"locale":"ar"}`:          {Locale: "ar"},
		`{"url":null,"other":[1]}`: {},
	} {
		var meta db.JSON[models.Meta]
		if err := meta.Scan(stored); err != nil {
			t.Errorf("%s: %v", stored, err)
		}
		if meta.V != want {
			t.Errorf("%s is read as %+v, want %+v", stored, meta.V, want)
		}
	}

	var meta db.JSON[models.Meta]
	if err := meta.Scan(`["ar"]`); err == nil {
		t.Error("a list with values is read as if it were empty")
	}
}
