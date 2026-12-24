package handlers_test

import (
	"fmt"
	"math"
	"slices"
	"testing"
	"testing/synctest"

	"go.laravel.com/webtest"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func (d desk) move(body map[string]any) *webtest.Response {
	d.t.Helper()

	return d.ActingAs(d.omar).PostJSON(developersPath+"/moves", body)
}

func (b board) statusOf(report models.Report) models.Status {
	for _, card := range b.Reports {
		if card.ID == report.ID {
			return card.Status
		}
	}

	return ""
}

// reopened is a report whose reporter has said that the fix did not help.
func (d desk) reopened() models.Report {
	d.t.Helper()

	return d.report(models.Report{Status: models.StatusInReview, ReporterAnswer: new(models.AnswerNotFixed), ReporterAnsweredAt: new(d.Now())})
}

func TestMovingACard(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report, other := desk.report(models.Report{}), desk.report(models.Report{Status: models.StatusInReview})
	told := desk.told()

	moved := boardOf(t, desk.move(map[string]any{"report": report.ID, "status": "in_progress", "shown": "new"}).AssertOK())
	if moved.statusOf(report) != models.StatusInProgress || moved.statusOf(other) != models.StatusInReview {
		t.Errorf("the answer has the board %+v", moved.Reports)
	}
	want := events.StatusChanged{ReportID: report.ID, From: "new", To: "in_progress", ActorID: desk.omar.AuthIdentifier()}
	if got := told.Dispatched[events.StatusChanged](); !slices.Equal(got, []events.StatusChanged{want}) {
		t.Errorf("listeners heard %+v, want %+v", got, want)
	}

	// Back where it was, and onto the place where it is.
	desk.move(map[string]any{"report": report.ID, "status": "new", "shown": "in_progress"}).AssertOK()
	desk.move(map[string]any{"report": report.ID, "status": "new", "shown": "new"}).AssertOK()
	if lines := actionsOf(t, desk.Client, report); len(lines) != 2 {
		t.Errorf("the history has %+v, want two moves", lines)
	}
	desk.AssertDatabaseMissing("feedback_reads", map[string]any{"feedback_item_id": report.ID})
}

func TestTheFieldsOfAMoveAreChecked(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})

	desk.move(map[string]any{}).AssertUnprocessable().AssertInvalid("report", "status", "shown")
	for _, value := range []any{nil, "", "done", []string{"new"}} {
		onlyInvalid(t, desk.move(map[string]any{"report": report.ID, "status": value, "shown": "new"}), "status")
		onlyInvalid(t, desk.move(map[string]any{"report": report.ID, "status": "in_review", "shown": value}), "shown")
		onlyInvalid(t, desk.change(report, "/status", map[string]any{"status": value, "shown": "new"}), "status")
		onlyInvalid(t, desk.change(report, "/status", map[string]any{"status": "in_review", "shown": value}), "shown")
	}
	for _, value := range []any{nil, "latest", []int64{report.ID}} {
		onlyInvalid(t, desk.move(map[string]any{"report": value, "status": "in_review", "shown": "new"}), "report")
	}
	desk.move(map[string]any{"report": math.MaxInt64, "status": "in_review", "shown": "new"}).AssertNotFound()

	desk.AssertDatabaseHas("feedback_items", map[string]any{"id": report.ID, "status": "new"}).AssertDatabaseEmpty("feedback_activities")
}

func TestAMoveFromAScreenThatMissedTheReopening(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.reopened()
	refusal := map[string]any{
		"code":    "reopened",
		"message": fmt.Sprintf("The reporter reopened report #%d because the problem is not fixed yet. Your change was not saved.", report.ID),
	}

	refused := desk.move(map[string]any{"report": report.ID, "status": "closed", "shown": "resolved"}).AssertConflict().AssertJSON(refusal)
	if shown := boardOf(t, refused); shown.statusOf(report) != models.StatusInReview {
		t.Errorf("the refusal has the board %+v, want the report where it is", shown.Reports)
	}
	refused = desk.change(report, "/status", map[string]any{"status": "closed", "shown": "resolved"}).AssertConflict().AssertJSON(refusal)
	if shown := developerReportOf(t, refused); shown.ID != report.ID || shown.Status != models.StatusInReview {
		t.Errorf("the refusal has %+v, want the report as it is", shown)
	}
	desk.AssertDatabaseEmpty("feedback_activities")

	desk.move(map[string]any{"report": report.ID, "status": "closed", "shown": "in_review"}).AssertOK()
	desk.AssertDatabaseHas("feedback_items", map[string]any{"id": report.ID, "status": "closed"})
}

func TestAMoveWhileAReplyIsBeingSent(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		desk := newDesk(t, withOutcomes())
		report := desk.report(models.Report{})
		waiting := desk.prepared(models.PreparedReply{ReportID: report.ID})
		desk.holdReplyOf(report)

		refused := desk.move(map[string]any{"report": report.ID, "status": "resolved", "shown": "new"}).
			AssertConflict().AssertJSON(map[string]any{"code": "busy", "message": "Try again in a moment."})
		if shown := boardOf(t, refused); shown.statusOf(report) != models.StatusNew {
			t.Errorf("the refusal has the board %+v, want the report where it is", shown.Reports)
		}
		refused = desk.change(report, "/status", map[string]any{"status": "resolved", "shown": "new"}).
			AssertConflict().AssertJSON(map[string]any{"code": "busy", "message": "Another change to this reply is in progress. Try again in a moment."})
		if shown := developerReportOf(t, refused); shown.Status != models.StatusNew || shown.Prepared == nil {
			t.Errorf("the refusal has %+v, want the report as it is", shown)
		}
		if reply := desk.Find[models.PreparedReply](waiting.ID); reply.State != models.ReplyDraft {
			t.Errorf("the reply is %s, want a draft", reply.State)
		}
		desk.AssertDatabaseEmpty("feedback_activities")

		// Only what ends a report has to wait for its reply.
		desk.move(map[string]any{"report": report.ID, "status": "in_review", "shown": "new"}).AssertOK()
	})
}

func TestTheStatusesOfTwoDevelopersAreBothKept(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})

	desk.ActingAs(desk.dana).PostJSON(developerPath(report)+"/status", map[string]any{"status": "in_review", "shown": "new"}).AssertOK()
	// Omar still sees the report as new.
	after := developerReportOf(t, desk.change(report, "/status", map[string]any{"status": "in_progress", "shown": "new"}).AssertOK())

	if after.Status != models.StatusInProgress || len(after.Feed) != 2 {
		t.Fatalf("the report is %+v, want two moves", after)
	}
	for i, want := range [][3]string{{"Omar", "in_review", "in_progress"}, {"Dana", "new", "in_review"}} {
		if line := after.Feed[i]; line.Action != "status_changed" || textOf(line.Actor) != want[0] || textOf(line.From) != want[1] || textOf(line.To) != want[2] {
			t.Errorf("line %d of the feed is %+v, want %v", i, line, want)
		}
	}
}

func TestSettingAPriority(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})

	urgent := developerReportOf(t, desk.change(report, "/priority", map[string]any{"priority": "urgent"}).AssertOK())
	if urgent.Priority == nil || *urgent.Priority != models.PriorityUrgent || textOf(urgent.Feed[0].To) != "urgent" {
		t.Errorf("the report is %+v, want it urgent", urgent)
	}
	cleared := developerReportOf(t, desk.change(report, "/priority", map[string]any{"priority": nil}).AssertOK())
	if cleared.Priority != nil || cleared.Feed[0].Action != "priority_changed" || cleared.Feed[0].To != nil {
		t.Errorf("the report is %+v, want no priority", cleared)
	}

	for _, body := range []map[string]any{{}, {"priority": "highest"}, {"priority": []string{"high"}}} {
		onlyInvalid(t, desk.change(report, "/priority", body), "priority")
	}
	if lines := actionsOf(t, desk.Client, report); len(lines) != 2 {
		t.Errorf("the history has %+v, want two changes", lines)
	}
}

func TestTakingAReport(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})
	assign := func(developer *testapp.User, assignee any) developerReport {
		t.Helper()

		return developerReportOf(t, desk.ActingAs(developer).PostJSON(developerPath(report)+"/assignee", map[string]any{"assignee": assignee}).AssertOK())
	}

	if taken := assign(desk.omar, "me"); textOf(taken.Assignee) != "Omar" {
		t.Errorf("the report is of %v, want Omar", taken.Assignee)
	}
	if taken := assign(desk.dana, "me"); textOf(taken.Assignee) != "Dana" {
		t.Errorf("the report is of %v, want Dana", taken.Assignee)
	}
	left := assign(desk.omar, nil)
	if left.Assignee != nil {
		t.Errorf("the report is of %s, want nobody", *left.Assignee)
	}
	for i, want := range [][3]string{{"unassigned", "Omar", ""}, {"assigned", "Dana", "Dana"}, {"assigned", "Omar", "Omar"}} {
		if line := left.Feed[i]; line.Action != want[0] || textOf(line.Actor) != want[1] || textOf(line.Assignee) != want[2] {
			t.Errorf("line %d of the feed is %+v, want %v", i, line, want)
		}
	}

	// Developers take reports, and give none to others.
	for _, body := range []map[string]any{{}, {"assignee": desk.dana.AuthIdentifier()}, {"assignee": desk.dana.ID}, {"assignee": []string{"me"}}} {
		onlyInvalid(t, desk.change(report, "/assignee", body), "assignee")
	}
	desk.AssertDatabaseHas("feedback_items", map[string]any{"id": report.ID, "assignee_id": nil, "assignee_type": nil})
}
