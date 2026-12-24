package reports_test

import (
	"testing"
	"time"

	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func (d desk) firstVisit(developer models.UserRef) time.Time {
	d.t.Helper()
	first, err := reports.FirstVisit(d.Context(), developer)
	d.must(err)

	return first
}

func TestTheFirstVisitOfADeveloperIsKept(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	now := d.FreezeSecond().Now()

	if got := d.firstVisit(d.omar.Ref()); !got.Equal(now) {
		t.Errorf("the first visit was at %v, want %v", got, now)
	}
	d.Travel(time.Hour)
	if got := d.firstVisit(d.omar.Ref()); !got.Equal(now) {
		t.Errorf("after an hour the first visit was at %v, want %v", got, now)
	}
	d.AssertDatabaseCount("feedback_reads", 1)

	// Everyone has their own, also a user of another table with the same key.
	for _, other := range []models.UserRef{d.dana.Ref(), {Type: "admin", ID: d.omar.Ref().ID}} {
		if got := d.firstVisit(other); !got.Equal(now.Add(time.Hour)) {
			t.Errorf("the first visit of %v was at %v, want %v", other, got, now.Add(time.Hour))
		}
	}
	d.AssertDatabaseCount("feedback_reads", 3)
}

func TestTheEarlierOfTwoFirstVisitsCounts(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	now := d.FreezeSecond().Now()
	for _, ago := range []time.Duration{time.Minute, time.Hour, time.Second} {
		d.must(model.Create(d.Context(), &models.Read{Reader: d.omar.Ref(), ReadAt: now.Add(-ago)}))
	}

	if got := d.firstVisit(d.omar.Ref()); !got.Equal(now.Add(-time.Hour)) {
		t.Errorf("the first visit was at %v, want %v", got, now.Add(-time.Hour))
	}
}

func TestADeveloperHasOneReadOfAReport(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	first := d.FreezeSecond().Now()
	report := d.report(models.Report{})
	visited := d.firstVisit(d.omar.Ref())

	d.must(reports.MarkReadBy(d.Context(), d.omar.Ref(), report.ID))
	d.must(reports.MarkReadBy(d.Context(), d.dana.Ref(), report.ID))
	d.Travel(time.Minute)
	d.must(reports.MarkReadBy(d.Context(), d.omar.Ref(), report.ID))

	d.AssertDatabaseCount("feedback_reads", 3)
	d.AssertDatabaseHas("feedback_reads", db.Values{"feedback_item_id": report.ID, "reader_id": d.omar.AuthIdentifier(), "read_at": first.Add(time.Minute)})
	d.AssertDatabaseHas("feedback_reads", db.Values{"feedback_item_id": report.ID, "reader_id": d.dana.AuthIdentifier(), "read_at": first})
	if got := d.firstVisit(d.omar.Ref()); !got.Equal(visited) {
		t.Errorf("reading a report moved the first visit to %v", got)
	}

	// The reads go with their report, and the first visit stays.
	_, err := model.Destroy[models.Report](d.Context(), report.ID)
	d.must(err)
	d.AssertDatabaseCount("feedback_reads", 1).AssertDatabaseHas("feedback_reads", db.Values{"feedback_item_id": nil})
}
