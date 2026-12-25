package models_test

import (
	"slices"
	"testing"

	"go.laravel.com/db"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

func TestTheEventsKnowEveryStatus(t *testing.T) {
	known := []events.Status{
		events.StatusNew, events.StatusInReview, events.StatusInProgress,
		events.StatusResolved, events.StatusClosed, events.StatusDeclined,
	}
	if !slices.EqualFunc(models.Statuses, known, func(status models.Status, event events.Status) bool { return string(status) == string(event) }) {
		t.Errorf("the events know %v, want %v", known, models.Statuses)
	}
}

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
