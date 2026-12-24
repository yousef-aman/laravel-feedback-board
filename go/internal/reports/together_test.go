package reports_test

import (
	"slices"
	"sync"
	"testing"

	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// together runs the acts at the same moment and gives their errors in the same order.
func together(acts ...func() error) []error {
	failed := make([]error, len(acts))
	start := make(chan struct{})
	var group sync.WaitGroup
	for i, act := range acts {
		group.Go(func() {
			<-start
			failed[i] = act()
		})
	}
	close(start)
	group.Wait()

	return failed
}

func TestMovesAtTheSameTimeFollowEachOther(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.NewIsolated(t))
	report := d.report(models.Report{})
	told := d.events()

	var moves []func() error
	for _, to := range models.Statuses {
		for _, actor := range []*testapp.User{d.omar, d.dana} {
			moves = append(moves, func() error {
				return reports.ChangeStatus(d.Context(), report.ID, reports.Move{To: to}, actor.Ref())
			})
		}
	}
	for _, err := range together(moves...) {
		d.must(err)
	}

	at := models.StatusNew
	history := d.history(report)
	for i, line := range history {
		if *line.FromStatus != at {
			t.Errorf("line %d of the history starts at %s, want %s", i, *line.FromStatus, at)
		}
		at = *line.ToStatus
	}
	if got := d.stored(report).Status; got != at {
		t.Errorf("the report is %s, want %s", got, at)
	}
	if got := len(told.Dispatched[events.StatusChanged]()); got != len(history) {
		t.Errorf("listeners heard of %d changes, want %d", got, len(history))
	}
}

func TestAReplyIsSentOnce(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.NewIsolated(t))
	report := d.report(models.Report{})
	reply := d.approved(models.PreparedReply{ReportID: report.ID, ImagePath: new("1/after.png")}, d.omar, models.ViaBoard)

	send := func() error { return acts["send"](d, reply, reply.Fingerprint()) }
	release := func() error { return d.replies.Release(d.Context(), reply, models.ViaCommand) }
	failed := together(send, send, send, release, release, release)

	sent := 0
	for _, err := range failed {
		if err == nil {
			sent++
		} else if err != reports.ProblemNotWaiting {
			t.Errorf("one of them got %v, want %v", err, reports.ProblemNotWaiting)
		}
	}
	if sent != 1 {
		t.Errorf("it was sent %d times", sent)
	}
	d.AssertDatabaseCount("feedback_comments", 1).AssertDatabaseCount("feedback_attachments", 1).AssertDatabaseCount("feedback_activities", 2)
	d.Disk("local").AssertExists("1/after.png")
}

func TestAReplyIsSentAsItWasShown(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.NewIsolated(t))
	for range 10 {
		report := d.report(models.Report{})
		reply := d.prepared(models.PreparedReply{ReportID: report.ID, Body: "Shown."})
		shown := reply.Fingerprint()

		failed := together(
			func() error { return acts["edit"](d, reply, shown) },
			func() error { return acts["send"](d, reply, shown) },
		)

		editedFirst := failed[0] == nil && failed[1] == reports.ProblemChanged
		sentFirst := failed[0] == reports.ProblemNotWaiting && failed[1] == nil
		if !editedFirst && !sentFirst {
			t.Fatalf("editing gave %v and sending %v", failed[0], failed[1])
		}
		stored := d.reply(reply)
		if editedFirst && (stored.State != models.ReplyDraft || stored.Body != "Edited.") {
			t.Errorf("the edited reply was stored as %+v", stored)
		}
		if sentFirst && (stored.State != models.ReplySent || d.Find[models.Comment](*stored.CommentID).Body != "Shown.") {
			t.Errorf("the sent reply was stored as %+v", stored)
		}
	}
}

func TestAReportThatEndsWhileItsReplyIsSent(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.NewIsolated(t))
	for range 10 {
		report := d.report(models.Report{})
		reply := d.prepared(models.PreparedReply{ReportID: report.ID, Outcome: models.StatusResolved})

		failed := together(
			func() error {
				return reports.ChangeStatus(d.Context(), report.ID, reports.Move{To: models.StatusDeclined}, d.omar.Ref())
			},
			func() error { return acts["send"](d, reply, reply.Fingerprint()) },
		)
		d.must(failed[0])

		var changes []models.Status
		for _, line := range d.history(report) {
			if line.Action == models.ActionStatusChanged {
				changes = append(changes, *line.ToStatus)
			}
		}
		stored := d.reply(reply)
		switch failed[1] {
		case nil:
			if stored.State != models.ReplySent || !slices.Equal(changes, []models.Status{models.StatusResolved, models.StatusDeclined}) {
				t.Errorf("the reply is %s and the report went to %v", stored.State, changes)
			}
		case reports.ProblemNotWaiting:
			if !isDiscarded(stored) || !slices.Equal(changes, []models.Status{models.StatusDeclined}) {
				t.Errorf("the reply is %s and the report went to %v", stored.State, changes)
			}
		default:
			t.Errorf("sending gave %v", failed[1])
		}
	}
}

func TestDraftsAtTheSameTimeLeaveOne(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.NewIsolated(t))
	report := d.report(models.Report{})

	prepare := func() error {
		_, err := d.replies.Prepare(d.Context(), report.ID, laptop(d.omar), reports.AgentReply{Outcome: models.StatusResolved, Body: "Fixed."})

		return err
	}
	for _, err := range together(prepare, prepare, prepare, prepare) {
		d.must(err)
	}

	states, err := model.Query[models.PreparedReply]().OrderBy("id").Pluck[models.ReplyState](d.Context(), "state")
	d.must(err)
	want := []models.ReplyState{models.ReplyDiscarded, models.ReplyDiscarded, models.ReplyDiscarded, models.ReplyDraft}
	if !slices.Equal(states, want) {
		t.Errorf("the replies are %v, want %v", states, want)
	}
}
