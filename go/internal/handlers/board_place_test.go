package handlers_test

import (
	"slices"
	"testing"
	"time"

	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// newColumn has the reports 5 4 3 2 1 in the column of the new ones, as 1 is the oldest.
// The ids start at 1 in a database of its own only.
func newColumn(t *testing.T) desk {
	t.Helper()
	desk := deskOf(t, testapp.NewIsolated(t))
	now := desk.FreezeSecond().Now()
	for day := range 5 {
		if report := desk.report(models.Report{CreatedAt: now.AddDate(0, 0, day-5)}); report.ID != int64(day+1) {
			t.Fatalf("a report got the id %d, want %d", report.ID, day+1)
		}
	}

	return desk
}

// put drops a card between two others. 0 stands for none.
func (d desk) put(report int64, shown, status models.Status, above, below int64) board {
	d.t.Helper()
	body := map[string]any{"report": report, "shown": shown, "status": status, "above": nil, "below": nil}
	if above != 0 {
		body["above"] = above
	}
	if below != 0 {
		body["below"] = below
	}

	return boardOf(d.t, d.move(body).AssertOK())
}

func (d desk) set(report int64, status models.Status) {
	d.t.Helper()
	if _, err := model.Query[models.Report]().WhereEq("id", report).Update(d.Context(), map[string]any{"status": status}); err != nil {
		d.t.Fatal(err)
	}
}

func (b board) column(status models.Status) []int64 {
	var ids []int64
	for _, card := range b.Reports {
		if card.Status == status {
			ids = append(ids, card.ID)
		}
	}

	return ids
}

func (d desk) wantColumn(status models.Status, want ...int64) {
	d.t.Helper()
	if got := d.board(d.dana).column(status); !slices.Equal(got, want) {
		d.t.Errorf("the column %s has %v, want %v", status, got, want)
	}
}

func TestACardStaysWhereItWasPut(t *testing.T) {
	t.Parallel()
	for name, test := range map[string]struct {
		card, above, below int64
		want               []int64
	}{
		"between two":     {1, 5, 4, []int64{5, 1, 4, 3, 2}},
		"at the top":      {2, 0, 5, []int64{2, 5, 4, 3, 1}},
		"at the bottom":   {5, 1, 0, []int64{4, 3, 2, 1, 5}},
		"one step up":     {3, 5, 4, []int64{5, 3, 4, 2, 1}},
		"one step down":   {3, 2, 1, []int64{5, 4, 2, 3, 1}},
		"where it stands": {3, 4, 2, []int64{5, 4, 3, 2, 1}},
		// The developer sees 5 and 2, as a filter hides those in between.
		"below the upper one": {1, 5, 2, []int64{5, 1, 4, 3, 2}},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			desk := newColumn(t)

			answer := desk.put(test.card, models.StatusNew, models.StatusNew, test.above, test.below)

			if got := answer.column(models.StatusNew); !slices.Equal(got, test.want) {
				t.Errorf("the answer has %v, want %v", got, test.want)
			}
			desk.wantColumn(models.StatusNew, test.want...)
		})
	}
}

func TestACardTakesItsPlaceInAnotherColumn(t *testing.T) {
	t.Parallel()
	desk := newColumn(t)
	desk.set(4, models.StatusInReview)
	desk.set(2, models.StatusInReview)

	desk.put(5, models.StatusNew, models.StatusInReview, 4, 2)

	desk.wantColumn(models.StatusInReview, 4, 5, 2)
	desk.wantColumn(models.StatusNew, 3, 1)
	desk.AssertDatabaseCount("feedback_activities", 1)

	// Without a place, a card goes to its last one, or to its date.
	desk.put(1, models.StatusNew, models.StatusNew, 0, 3)
	desk.put(1, models.StatusNew, models.StatusInReview, 0, 0)
	desk.put(3, models.StatusNew, models.StatusInReview, 0, 0)
	desk.wantColumn(models.StatusInReview, 1, 4, 5, 3, 2)
}

func TestTheOrderOfAColumnIsNoNews(t *testing.T) {
	t.Parallel()
	desk := newColumn(t)
	before := desk.Find[models.Report](1)
	told := desk.told()
	desk.Travel(5 * time.Minute)

	desk.put(1, models.StatusNew, models.StatusNew, 5, 4)

	after := desk.Find[models.Report](1)
	if !after.UpdatedAt.Equal(before.UpdatedAt) || after.ReporterActivityAt != nil {
		t.Errorf("the report was stored as %+v", after)
	}
	told.AssertNotDispatched[events.StatusChanged]()
	desk.AssertDatabaseEmpty("feedback_activities")
	for _, other := range []int64{2, 3, 4, 5} {
		desk.AssertDatabaseHas("feedback_items", map[string]any{"id": other, "board_position": nil})
	}
}

func TestANewReportIsAboveACardThatWasPutAtTheTop(t *testing.T) {
	t.Parallel()
	desk := newColumn(t)
	desk.put(2, models.StatusNew, models.StatusNew, 0, 5)
	desk.Travel(time.Minute)

	newest := desk.report(models.Report{CreatedAt: desk.Now()})

	desk.wantColumn(models.StatusNew, newest.ID, 2, 5, 4, 3, 1)
}

func TestACardGoesByTheOneThatIsStillThere(t *testing.T) {
	t.Parallel()
	for name, test := range map[string]struct{ gone, want []int64 }{
		"the lower one":        {[]int64{4}, []int64{5, 1, 3, 2}},
		"the upper one":        {[]int64{3}, []int64{5, 4, 1, 2}},
		"neither, so it stays": {[]int64{3, 4}, []int64{5, 2, 1}},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			desk := newColumn(t)
			for _, report := range test.gone {
				desk.set(report, models.StatusClosed)
			}

			desk.put(1, models.StatusNew, models.StatusNew, 4, 3)

			desk.wantColumn(models.StatusNew, test.want...)
		})
	}
}

func TestThereIsRoomBetweenReportsOfTheSameSecond(t *testing.T) {
	t.Parallel()
	desk := newColumn(t)
	if _, err := model.Query[models.Report]().Update(desk.Context(), map[string]any{"created_at": desk.Now()}); err != nil {
		t.Fatal(err)
	}
	order := []int64{5, 4, 3, 2, 1}
	desk.wantColumn(models.StatusNew, order...)

	// The last card goes to the second place each time.
	for range 30 {
		card := order[4]
		desk.put(card, models.StatusNew, models.StatusNew, order[0], order[1])
		order = slices.Insert(order[:4], 1, card)
		desk.wantColumn(models.StatusNew, order...)
	}
}

func TestANewPlaceDoesNotBringAReportBack(t *testing.T) {
	t.Parallel()
	desk := newColumn(t)
	desk.set(3, models.StatusInProgress)

	desk.put(3, models.StatusNew, models.StatusNew, 5, 4)

	desk.AssertDatabaseHas("feedback_items", map[string]any{"id": 3, "status": "in_progress", "board_position": nil})
	desk.AssertDatabaseEmpty("feedback_activities")
}

func TestThePlaceOfACardIsChecked(t *testing.T) {
	t.Parallel()
	desk := newColumn(t)

	for _, field := range []string{"above", "below"} {
		onlyInvalid(t, desk.move(map[string]any{"report": 1, "status": "new", "shown": "new", field: "x"}), field)
		onlyInvalid(t, desk.move(map[string]any{"report": 1, "status": "new", "shown": "new", field: []int{2}}), field)
	}
}
