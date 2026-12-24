package handlers_test

import (
	"context"
	"slices"
	"sync/atomic"
	"testing"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

var noon = time.Date(2026, 10, 31, 12, 0, 0, 0, time.UTC)

type reportRow struct {
	ID      int64
	Replies int
	Unread  int
}

func myReports(t *testing.T, client *laraveltest.Client) []reportRow {
	t.Helper()
	var list struct{ Data []reportRow }
	decode(t, client.GetJSON(reportsPath).AssertOK().Body, &list)

	return list.Data
}

// counting counts the queries of every request to the app.
func counting(queries *atomic.Int64) laraveltest.Option {
	return laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.QueryListener = func(context.Context, db.ExecutedQuery) { queries.Add(1) }
	})
}

func TestTheListOfAReporter(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	client.TravelTo(noon)
	lena := testapp.CreateUser(t, client, testapp.User{})
	yara := testapp.CreateUser(t, client, testapp.User{Email: "yara@example.test"})
	add := func(reporter *testapp.User, created, active time.Duration) int64 {
		report := models.Report{Type: models.TypeFeature, CreatedAt: noon.Add(-created)}
		if active > 0 {
			report.ReporterActivityAt = new(noon.Add(-active))
		}

		return testapp.CreateReport(t, client, reporter, report).ID
	}
	old := add(lena, 72*time.Hour, 72*time.Hour)
	recent := add(lena, 24*time.Hour, 24*time.Hour)
	sameMoment := add(lena, 48*time.Hour, 24*time.Hour)
	answered := add(lena, 216*time.Hour, time.Hour)
	imported := add(lena, 2*time.Hour, 0) // nothing but the moment it was created
	add(yara, time.Hour, time.Hour)
	testapp.CreateReport(t, client, &testapp.User{}, models.Report{})

	res := client.ActingAs(lena).GetJSON(reportsPath).AssertOK().AssertHeader("Cache-Control", "no-store, private")

	row := func(id int64, activity string) map[string]any {
		return map[string]any{"id": id, "type": "feature", "title": "Save fails", "status": "new", "activity_at": activity, "replies": 0, "unread": 0}
	}
	res.AssertExactJSON(map[string]any{"data": []any{
		row(answered, "2026-10-31T11:00:00+00:00"),
		row(imported, "2026-10-31T10:00:00+00:00"),
		row(sameMoment, "2026-10-30T12:00:00+00:00"),
		row(recent, "2026-10-30T12:00:00+00:00"),
		row(old, "2026-10-28T12:00:00+00:00"),
	}})
}

func TestTheListCountsWhatItsReporterCanRead(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	client.TravelTo(noon)
	lena := testapp.CreateUser(t, client, testapp.User{})
	omar := testapp.CreateUser(t, client, testapp.User{Email: "omar@example.test", IsDeveloper: true})
	add := func(readAt *time.Time) models.Report {
		report := testapp.CreateReport(t, client, lena, models.Report{CreatedAt: noon.Add(-24 * time.Hour), ReporterReadAt: readAt})
		for _, comment := range []models.Comment{
			{CreatedAt: noon.Add(-2 * time.Hour)},
			{CreatedAt: noon.Add(-time.Hour)},
			{CreatedAt: noon.Add(-time.Minute)},
			{CreatedAt: noon.Add(-time.Minute), IsInternal: true},
			{CreatedAt: noon.Add(-time.Minute), AuthorRole: models.RoleAI, IsInternal: true},
			{CreatedAt: noon.Add(-time.Minute), AuthorRole: models.RoleReporter},
		} {
			comment.ReportID = report.ID
			testapp.CreateComment(t, client, omar, comment)
		}
		testapp.CreateComment(t, client, nil, models.Comment{ReportID: report.ID, AuthorRole: models.RoleAI, CreatedAt: noon})

		return report
	}
	read := add(new(noon.Add(-time.Hour)))
	unread := add(nil)

	want := []reportRow{{ID: unread.ID, Replies: 5, Unread: 4}, {ID: read.ID, Replies: 5, Unread: 2}}
	for range 2 {
		if got := myReports(t, client.ActingAs(lena)); !slices.Equal(got, want) {
			t.Errorf("the list has %+v, want %+v", got, want)
		}
	}
	client.AssertDatabaseHas("feedback_items", map[string]any{"id": unread.ID, "reporter_read_at": nil})
}

func TestWhoHasAList(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	former := testapp.CreateUser(t, client, testapp.User{Email: "former@example.test", CannotReport: true})
	report := testapp.CreateReport(t, client, former, models.Report{})
	stranger := testapp.CreateUser(t, client, testapp.User{Email: "stranger@example.test", CannotReport: true})

	client.GetJSON(reportsPath).AssertUnauthorized()
	client.ActingAs(lena).GetJSON(reportsPath).AssertOK().AssertExactJSON(map[string]any{"data": []any{}})
	client.ActingAs(stranger).GetJSON(reportsPath).AssertForbidden()
	if got := myReports(t, client.ActingAs(former)); len(got) != 1 || got[0].ID != report.ID {
		t.Errorf("a former reporter has the list %+v", got)
	}
}

func TestTheListTakesTheSameQueriesForEveryLength(t *testing.T) {
	t.Parallel()
	var queries atomic.Int64
	client := testapp.New(t, counting(&queries))
	lena := testapp.CreateUser(t, client, testapp.User{})
	add := func(reports int) {
		for range reports {
			report := testapp.CreateReport(t, client, lena, models.Report{})
			comment := testapp.CreateComment(t, client, nil, models.Comment{ReportID: report.ID, AuthorRole: models.RoleAI})
			createFile(t, client, models.Attachment{ReportID: report.ID, CommentID: &comment.ID, OriginalName: "a.png"})
		}
	}
	listed := func(reports int) int64 {
		before := queries.Load()
		if got := myReports(t, client.ActingAs(lena)); len(got) != reports {
			t.Errorf("the list has %d reports, want %d", len(got), reports)
		}

		return queries.Load() - before
	}

	add(3)
	three := listed(3)
	add(9)
	if twelve := listed(12); twelve != three {
		t.Errorf("twelve reports took %d queries, and three took %d", twelve, three)
	}
}
