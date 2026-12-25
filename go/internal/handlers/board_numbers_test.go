package handlers_test

import (
	"context"
	"slices"
	"strings"
	"testing"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// resolvedAfter is a report that was resolved now, after so many seconds.
func (d desk) resolvedAfter(seconds int) models.Report {
	d.t.Helper()
	now := d.Now()

	return d.report(models.Report{
		Status: models.StatusResolved, CreatedAt: now.Add(-time.Duration(seconds) * time.Second), ResolvedAt: &now,
	})
}

func TestTheMedianTimeOfAResolution(t *testing.T) {
	t.Parallel()
	for name, test := range map[string]struct {
		seconds []int
		median  int64
	}{
		"of one":                      {[]int{600}, 600},
		"the one in the middle":       {[]int{600, 60, 6000}, 600},
		"between two in the middle":   {[]int{600, 1200, 60, 6000}, 900},
		"without a part of a second":  {[]int{60, 61}, 60},
		"zero when it is dated wrong": {[]int{-3600}, 0},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			desk := newDesk(t)
			desk.TravelTo(noon)
			for _, seconds := range test.seconds {
				desk.resolvedAfter(seconds)
			}
			desk.report(models.Report{})

			got := desk.board(desk.omar).Numbers
			if got.Resolved != len(test.seconds) || got.Median == nil || *got.Median != test.median {
				t.Errorf("the numbers are %+v, want a median of %d for %d", got, test.median, len(test.seconds))
			}
		})
	}
}

func TestWhatWasResolvedLately(t *testing.T) {
	t.Parallel()
	monthAgo := noon.AddDate(0, 0, -30)
	for name, test := range map[string]struct {
		status     models.Status
		resolvedAt *time.Time
		counts     bool
	}{
		"resolved":                             {models.StatusResolved, &noon, true},
		"closed after it was resolved":         {models.StatusClosed, &noon, true},
		"closed without a resolution":          {models.StatusClosed, nil, false},
		"declined after it was resolved":       {models.StatusDeclined, &noon, false},
		"in review":                            {models.StatusInReview, nil, false},
		"30 days ago, to the second":           {models.StatusResolved, &monthAgo, true},
		"one second more than thirty days ago": {models.StatusResolved, new(monthAgo.Add(-time.Second)), false},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			desk := newDesk(t)
			// The second counts as a whole.
			desk.TravelTo(noon.Add(900 * time.Millisecond))
			report := desk.report(models.Report{Status: test.status, ResolvedAt: test.resolvedAt, CreatedAt: noon.AddDate(-1, 0, 0), ReporterAnswer: new(models.AnswerFixed)})

			got := desk.board(desk.omar).Numbers
			if counts := got.Resolved == 1 && got.Confirmed == 1 && got.Median != nil; counts != test.counts {
				t.Errorf("report %d counts: %t, want %t: %+v", report.ID, counts, test.counts, got)
			}
		})
	}
}

func TestAReportCountsWithItsLastResolution(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	desk.TravelTo(noon)
	report := desk.report(models.Report{})
	move := func(from, to string) {
		t.Helper()
		desk.change(report, "/status", map[string]any{"status": to, "shown": from}).AssertOK()
	}
	desk.Travel(time.Minute)
	move("new", "resolved")
	desk.Travel(time.Minute)
	move("resolved", "in_review")
	if got := desk.board(desk.omar).Numbers; got.Resolved != 0 || got.Median != nil {
		t.Errorf("the numbers are %+v, want none for a report that is open again", got)
	}
	desk.Travel(time.Hour)
	move("in_review", "resolved")

	if got := desk.board(desk.omar).Numbers; got.Resolved != 1 || got.Median == nil || *got.Median != 3720 {
		t.Errorf("the numbers are %+v, want one resolution after 62 minutes", got)
	}
}

func TestWhatAgentsResolved(t *testing.T) {
	t.Parallel()
	desk := newDesk(t, withOutcomes())
	desk.TravelTo(noon)
	byAgent := func(want int, when string) {
		t.Helper()
		if got := desk.board(desk.omar).Numbers.ByAgent; got == nil || *got != want {
			t.Errorf("%s: agents resolved %v, want %d", when, got, want)
		}
	}
	send := func(report models.Report, outcome models.Status) {
		t.Helper()
		reply := desk.prepared(models.PreparedReply{ReportID: report.ID, Outcome: outcome})
		desk.decide(report, "send", reply.Fingerprint()).AssertOK()
		desk.Travel(time.Minute)
	}
	move := func(report models.Report, from, to string) {
		t.Helper()
		desk.change(report, "/status", map[string]any{"status": to, "shown": from}).AssertOK()
		desk.Travel(time.Minute)
	}
	report, declined := desk.report(models.Report{}), desk.report(models.Report{})

	byAgent(0, "before anything was sent")
	send(report, models.StatusResolved)
	byAgent(1, "after a reply")
	move(report, "resolved", "closed")
	byAgent(1, "after the report was closed")
	move(report, "closed", "in_review")
	byAgent(0, "after the report was opened again")
	move(report, "in_review", "resolved")
	byAgent(0, "after a developer resolved it without a reply")
	move(report, "resolved", "in_review")
	send(report, models.StatusResolved)
	byAgent(1, "after a second reply")

	reply := desk.prepared(models.PreparedReply{ReportID: declined.ID, Outcome: models.StatusDeclined})
	desk.decide(declined, "send", reply.Fingerprint()).AssertOK()
	desk.change(declined, "/status", map[string]any{"status": "resolved", "shown": "declined"}).AssertOK() // in the same moment
	byAgent(1, "after a reply that declined a report")
}

func TestNothingIsAskedAboutAgentsWhileOutcomesAreOff(t *testing.T) {
	t.Parallel()
	var asked []string
	desk := newDesk(t, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.QueryListener = func(_ context.Context, query db.ExecutedQuery) {
			if strings.Contains(query.SQL, "feedback_prepared_replies") {
				asked = append(asked, query.SQL)
			}
		}
	}))
	report := desk.resolvedAfter(60)
	desk.prepared(models.PreparedReply{ReportID: report.ID, State: models.ReplySent, SentAt: report.ResolvedAt})
	asked = nil

	if got := desk.board(desk.omar).Numbers; got.ByAgent != nil || got.Resolved != 1 {
		t.Errorf("the numbers are %+v, want nothing about agents", got)
	}
	desk.open(desk.omar, report)
	if len(asked) != 0 {
		t.Errorf("the board asked %q", asked)
	}
}

func TestEveryNotYetCounts(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	desk.TravelTo(noon)
	report := desk.report(models.Report{Status: models.StatusClosed, ReporterAnswer: new(models.AnswerNotFixed)})
	for action, created := range map[models.Action][]time.Time{
		models.ActionReporterReopened:  {noon, noon, noon.AddDate(0, 0, -30), noon.AddDate(0, 0, -30).Add(-time.Second)},
		models.ActionReporterConfirmed: {noon},
	} {
		for _, created := range created {
			activity := &models.Activity{ReportID: report.ID, Actor: desk.lena.Ref(), Action: action, CreatedAt: created}
			if err := model.Create(desk.Context(), activity); err != nil {
				t.Fatal(err)
			}
		}
	}

	if got := desk.board(desk.omar).Numbers; got.NotYet != 3 || got.Confirmed != 0 {
		t.Errorf("the numbers are %+v, want three times a no", got)
	}
}

func TestTheReportersAnswerIsOnTheBoard(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	for _, test := range []struct {
		fixed             bool
		answer            models.Answer
		action            string
		confirmed, notYet int
	}{
		{true, models.AnswerFixed, "reporter_confirmed", 1, 0},
		{false, models.AnswerNotFixed, "reporter_reopened", 1, 1},
	} {
		report := resolved(t, desk.Client, desk.lena)
		answer(desk.ActingAs(desk.lena), report, map[string]any{"fixed": test.fixed, "asked_at": askedAt, "note": "Still broken"}).AssertOK()

		board, opened := desk.board(desk.omar), desk.open(desk.omar, report)
		if board.Numbers.Confirmed != test.confirmed || board.Numbers.NotYet != test.notYet {
			t.Errorf("the numbers are %+v, want %d and %d", board.Numbers, test.confirmed, test.notYet)
		}
		inFeed := slices.ContainsFunc(opened.Feed, func(line entry) bool { return line.Action == test.action && textOf(line.Actor) == "Lena" })
		if opened.Answer == nil || *opened.Answer != test.answer || !inFeed {
			t.Errorf("the report has the answer %v and the feed %+v, want %s", opened.Answer, opened.Feed, test.action)
		}
	}
}
