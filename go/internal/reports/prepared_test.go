package reports_test

import (
	"context"
	"errors"
	"fmt"
	"maps"
	"slices"
	"testing"
	"testing/synctest"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/cache"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// acts are what Dana can do with a reply that she saw.
var acts = map[string]func(d desk, reply models.PreparedReply, shown string) error{
	"approve": func(d desk, reply models.PreparedReply, shown string) error {
		return d.replies.Approve(d.Context(), reply, shown, d.dana.Ref(), models.ViaBoard)
	},
	"edit": func(d desk, reply models.PreparedReply, shown string) error {
		return d.replies.Edit(d.Context(), reply, shown, "Edited.", d.dana.Ref())
	},
	"send": func(d desk, reply models.PreparedReply, shown string) error {
		return d.replies.Send(d.Context(), reply, shown, d.dana.Ref(), models.ViaBoard)
	},
	"discard": func(d desk, reply models.PreparedReply, shown string) error {
		return d.replies.Discard(d.Context(), reply, shown)
	},
}

func (d desk) reply(reply models.PreparedReply) models.PreparedReply {
	d.t.Helper()

	return d.Find[models.PreparedReply](reply.ID)
}

func (d desk) approved(reply models.PreparedReply, approver *testapp.User, via models.Via) models.PreparedReply {
	d.t.Helper()
	reply.State, reply.ApprovedBy, reply.ApprovedVia, reply.ApprovedAt = models.ReplyApproved, approver.Ref(), &via, new(d.Now())

	return d.prepared(reply)
}

// untouched fails when a refused act has changed the report or the reply.
func (d desk) untouched(report models.Report, reply models.PreparedReply) {
	d.t.Helper()
	if got := d.reply(reply); got.Fingerprint() != reply.Fingerprint() || !got.UpdatedAt.Equal(reply.UpdatedAt) {
		d.t.Errorf("the reply was changed to %+v, want %+v", got, reply)
	}
	if got := d.stored(report); got.Status != report.Status || !got.UpdatedAt.Equal(report.UpdatedAt) {
		d.t.Errorf("the report was changed to %+v, want %+v", got, report)
	}
	d.AssertDatabaseEmpty("feedback_comments").AssertDatabaseEmpty("feedback_activities")
}

func laptop(owner *testapp.User) models.AgentKey {
	return models.AgentKey{ID: 7, Owner: owner.Ref(), Name: "Laptop"}
}

func isDraft(reply models.PreparedReply) bool {
	return reply.State == models.ReplyDraft && reply.ApprovedBy == (models.UserRef{}) && reply.ApprovedVia == nil && reply.ApprovedAt == nil && reply.SentAt == nil
}

func isDiscarded(reply models.PreparedReply) bool {
	return reply.State == models.ReplyDiscarded && reply.SentAt == nil && hasNoImage(reply)
}

func hasNoImage(reply models.PreparedReply) bool {
	return reply.ImageDisk == nil && reply.ImagePath == nil && reply.ImageName == nil && reply.ImageMIME == nil && reply.ImageSize == nil &&
		reply.UploadTokenHash == nil && reply.UploadExpiresAt == nil
}

func TestAPreparedReplyIsADraft(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	report := d.stored(d.report(models.Report{}))
	told := d.events()
	d.Travel(time.Minute)
	commit := "a94a8fe5ccb19ba61c4c0873d391e987982fbbd3"

	reply, err := d.replies.Prepare(d.Context(), report.ID, laptop(d.omar), reports.AgentReply{
		Outcome: models.StatusResolved, Body: "Fixed.", Commit: &commit,
	})

	d.must(err)
	d.AssertDatabaseHas("feedback_prepared_replies", db.Values{
		"id": reply.ID, "feedback_item_id": report.ID, "outcome": "resolved", "body": "Fixed.", "state": "draft", "commit_sha": commit,
		"agent_key_id": 7, "agent_key_name": "Laptop", "prepared_by_type": "user", "prepared_by_id": d.omar.AuthIdentifier(),
		"approved_by_type": nil, "approved_by_id": nil, "approved_at": nil, "sent_at": nil,
	})
	d.untouched(report, *reply)
	told.AssertNothingDispatched()
}

func TestOneReplyWaitsForAReport(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	report, other := d.report(models.Report{}), d.report(models.Report{})
	first := d.prepared(models.PreparedReply{ReportID: report.ID, ImagePath: new("1/first.png")})
	elsewhere := d.prepared(models.PreparedReply{ReportID: other.ID, ImagePath: new("2/other.png")})
	written := reports.AgentReply{Outcome: models.StatusResolved, Body: "Two."}

	second, err := d.replies.Prepare(d.Context(), report.ID, laptop(d.omar), written)
	d.must(err)

	if got := d.reply(first); !isDiscarded(got) {
		t.Errorf("the first reply is now %+v, want it discarded", got)
	}
	if got := d.reply(elsewhere); got.State != models.ReplyDraft {
		t.Errorf("the reply of another report is now %s", got.State)
	}
	d.Disk("local").AssertMissing("1/first.png").AssertExists("2/other.png")
	waiting, err := d.replies.Waiting(d.Context(), report)
	d.must(err)
	if waiting == nil || waiting.ID != second.ID {
		t.Errorf("%+v waits, want %+v", waiting, second)
	}

	d.must(d.replies.Approve(d.Context(), *second, second.Fingerprint(), d.omar.Ref(), models.ViaBoard))
	if _, err := d.replies.Prepare(d.Context(), report.ID, laptop(d.omar), written); err != reports.ProblemApprovedExists {
		t.Errorf("another draft gave %v, want %v", err, reports.ProblemApprovedExists)
	}
	if got := d.reply(*second); got.State != models.ReplyApproved {
		t.Errorf("the approved reply is now %s", got.State)
	}

	written.Replace = true
	third, err := d.replies.Prepare(d.Context(), report.ID, laptop(d.omar), written)
	d.must(err)
	if got := d.reply(*second); got.State != models.ReplyDiscarded || third.State != models.ReplyDraft {
		t.Errorf("the replaced reply is %s and the new one %s", got.State, third.State)
	}
}

func TestAnEndedReportTakesNoReply(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	for _, status := range []models.Status{models.StatusResolved, models.StatusClosed, models.StatusDeclined} {
		report := d.report(models.Report{Status: status})
		left := d.approved(models.PreparedReply{ReportID: report.ID}, d.omar, models.ViaBoard)

		reply, err := d.replies.Prepare(d.Context(), report.ID, laptop(d.omar), reports.AgentReply{Outcome: models.StatusResolved, Body: "Fixed."})

		if err != reports.ProblemEnded || reply != nil {
			t.Errorf("%s gave %+v and %v, want %v", status, reply, err, reports.ProblemEnded)
		}
		if got := d.reply(left); !isDiscarded(got) {
			t.Errorf("%s: the reply that was left is %+v, want it discarded", status, got)
		}
	}
	d.AssertDatabaseCount("feedback_prepared_replies", 3)
}

func TestAReplyThatNoLongerWaits(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	report := d.stored(d.report(models.Report{}))
	d.Travel(time.Minute)
	for _, state := range []models.ReplyState{models.ReplySent, models.ReplyDiscarded} {
		reply := d.reply(d.prepared(models.PreparedReply{ReportID: report.ID, State: state}))
		for name, act := range acts {
			if err := act(d, reply, reply.Fingerprint()); err != reports.ProblemNotWaiting {
				t.Errorf("%s of a reply that is %s gave %v, want %v", name, state, err, reports.ProblemNotWaiting)
			}
		}
		if err := d.replies.Release(d.Context(), reply, models.ViaCommand); err != reports.ProblemNotWaiting {
			t.Errorf("releasing a reply that is %s gave %v, want %v", state, err, reports.ProblemNotWaiting)
		}
		d.untouched(report, reply)
	}
}

func TestAReplyThatChangedSinceItWasShown(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	// The app itself has ended the second report, and still the person learns first that the text is another.
	for _, status := range []models.Status{models.StatusNew, models.StatusClosed} {
		report := d.stored(d.report(models.Report{Status: status}))
		reply := d.prepared(models.PreparedReply{ReportID: report.ID})
		shown := reply.Fingerprint()
		d.must(model.Update(d.Context(), &reply, db.Values{"body": "Changed meanwhile."}))
		reply = d.reply(reply)
		d.Travel(time.Minute)

		for name, act := range acts {
			if err := act(d, reply, shown); err != reports.ProblemChanged {
				t.Errorf("%s of a report that is %s gave %v, want %v", name, status, err, reports.ProblemChanged)
			}
		}
		d.untouched(report, reply)
	}
}

func TestAReplyOfAReportThatHasEnded(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	all := maps.Clone(acts)
	all["release"] = func(d desk, reply models.PreparedReply, _ string) error {
		return d.replies.Release(d.Context(), reply, models.ViaCommand)
	}
	for name, act := range all {
		// The app itself has ended it, as every move on the board discards the reply.
		report := d.stored(d.report(models.Report{Status: models.StatusClosed}))
		reply := d.approved(models.PreparedReply{ReportID: report.ID, ImagePath: new("1/after.png")}, d.omar, models.ViaBoard)
		d.Travel(time.Minute)

		if err := act(d, reply, reply.Fingerprint()); err != reports.ProblemEnded {
			t.Errorf("%s gave %v, want %v", name, err, reports.ProblemEnded)
		}
		if got := d.reply(reply); !isDiscarded(got) {
			t.Errorf("%s left the reply %+v, want it discarded", name, got)
		}
		if got := d.stored(report); got.Status != models.StatusClosed || !got.UpdatedAt.Equal(report.UpdatedAt) {
			t.Errorf("%s left the report %+v, want %+v", name, got, report)
		}
		d.Disk("local").AssertMissing("1/after.png")
	}
	d.AssertDatabaseEmpty("feedback_comments").AssertDatabaseEmpty("feedback_activities")
}

func TestAnApprovalStartsTheWork(t *testing.T) {
	t.Parallel()
	for name, test := range map[string]struct {
		from, to models.Status
		outcome  models.Status
	}{
		"nobody has looked at it": {models.StatusNew, models.StatusInProgress, models.StatusResolved},
		"it is in review":         {models.StatusInReview, models.StatusInProgress, models.StatusResolved},
		"the work has begun":      {models.StatusInProgress, models.StatusInProgress, models.StatusResolved},
		"it will be declined":     {models.StatusNew, models.StatusNew, models.StatusDeclined},
		"it will be closed":       {models.StatusInReview, models.StatusInReview, models.StatusClosed},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			d := newDesk(t, testapp.New(t))
			now := d.FreezeSecond().Now()
			report := d.report(models.Report{Status: test.from})
			reply := d.prepared(models.PreparedReply{ReportID: report.ID, Outcome: test.outcome})
			told := d.events()

			d.must(d.replies.Approve(d.Context(), reply, reply.Fingerprint(), d.dana.Ref(), models.ViaTerminal))

			if got := d.reply(reply); got.State != models.ReplyApproved || got.ApprovedBy != d.dana.Ref() || *got.ApprovedVia != models.ViaTerminal || !same(got.ApprovedAt, &now) {
				t.Errorf("the reply was stored as %+v", got)
			}
			if got := d.stored(report); got.Status != test.to {
				t.Errorf("the report is %s, want %s", got.Status, test.to)
			}
			var want []events.StatusChanged
			if test.from != test.to {
				want = append(want, events.StatusChanged{ReportID: report.ID, From: events.Status(test.from), To: "in_progress", ActorID: d.dana.AuthIdentifier()})
			}
			if got := told.Dispatched[events.StatusChanged](); !slices.Equal(got, want) {
				t.Errorf("listeners heard %+v, want %+v", got, want)
			}
			told.AssertNotDispatched[events.Replied]()
			d.AssertDatabaseEmpty("feedback_comments")
		})
	}
}

func TestATerminalShowsNoImage(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	report := d.stored(d.report(models.Report{}))
	reply := d.reply(d.prepared(models.PreparedReply{ReportID: report.ID, ImagePath: new("1/after.png")}))
	shown := reply.Fingerprint()
	d.Travel(time.Minute)

	for name, err := range map[string]error{
		"an approval": d.replies.Approve(d.Context(), reply, shown, d.omar.Ref(), models.ViaTerminal),
		"sending":     d.replies.Send(d.Context(), reply, shown, d.omar.Ref(), models.ViaTerminal),
	} {
		if err != reports.ProblemHasImage {
			t.Errorf("%s gave %v, want %v", name, err, reports.ProblemHasImage)
		}
	}
	d.untouched(report, reply)

	d.must(d.replies.Approve(d.Context(), reply, shown, d.omar.Ref(), models.ViaBoard))
	d.must(d.replies.Release(d.Context(), reply, models.ViaTerminal))
	if got := d.reply(reply); got.State != models.ReplySent || *got.SentVia != models.ViaTerminal {
		t.Errorf("the reply that was approved on the board is %+v", got)
	}
}

func TestEditingAReply(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	draft := d.prepared(models.PreparedReply{ReportID: d.report(models.Report{}).ID})
	approved := d.approved(models.PreparedReply{ReportID: d.report(models.Report{}).ID}, d.omar, models.ViaTerminal)
	d.Travel(time.Hour)
	now := d.FreezeSecond().Now()

	d.must(d.replies.Edit(d.Context(), draft, draft.Fingerprint(), "Two.", d.dana.Ref()))
	d.must(d.replies.Edit(d.Context(), approved, approved.Fingerprint(), "Two.", d.dana.Ref()))

	if got := d.reply(draft); got.Body != "Two." || !isDraft(got) {
		t.Errorf("the draft was stored as %+v", got)
	}
	got := d.reply(approved)
	if got.Body != "Two." || got.State != models.ReplyApproved || got.ApprovedBy != d.dana.Ref() || *got.ApprovedVia != models.ViaBoard || !same(got.ApprovedAt, &now) {
		t.Errorf("the approved reply was stored as %+v, want it approved by the person who edited it", got)
	}
}

func TestAReplyIsSent(t *testing.T) {
	t.Parallel()
	for _, outcome := range []models.Status{models.StatusResolved, models.StatusDeclined, models.StatusClosed} {
		t.Run(string(outcome), func(t *testing.T) {
			t.Parallel()
			d := newDesk(t, testapp.New(t))
			now := d.FreezeSecond().Now()
			report := d.report(models.Report{})
			reply := d.prepared(models.PreparedReply{ReportID: report.ID, Outcome: outcome, Body: "Done."})
			// It is sent although nobody is left to read it.
			_, err := model.Destroy[testapp.User](d.Context(), d.lena.ID)
			d.must(err)
			told := d.events()

			d.must(d.replies.Send(d.Context(), reply, reply.Fingerprint(), d.dana.Ref(), models.ViaBoard))

			sent := d.reply(reply)
			if sent.State != models.ReplySent || sent.ApprovedBy != d.dana.Ref() || *sent.ApprovedVia != models.ViaBoard ||
				!same(sent.ApprovedAt, &now) || *sent.SentVia != models.ViaBoard || !same(sent.SentAt, &now) || sent.CommentID == nil {
				t.Fatalf("the reply was stored as %+v", sent)
			}
			comment := d.Find[models.Comment](*sent.CommentID)
			if comment.ReportID != report.ID || comment.Author != d.dana.Ref() || comment.AuthorRole != models.RoleDeveloper || comment.Body != "Done." || comment.IsInternal {
				t.Errorf("the comment was stored as %+v", comment)
			}
			stored := d.stored(report)
			if stored.Status != outcome || (outcome == models.StatusResolved) != same(stored.ResolvedAt, &now) {
				t.Errorf("the report was stored as %+v", stored)
			}
			wantReplied := []events.Replied{{ReportID: report.ID, CommentID: comment.ID, Quiet: true}}
			if got := told.Dispatched[events.Replied](); !slices.Equal(got, wantReplied) {
				t.Errorf("listeners heard %+v, want %+v", got, wantReplied)
			}
			wantChanged := []events.StatusChanged{{ReportID: report.ID, From: "new", To: events.Status(outcome), ActorID: d.dana.AuthIdentifier(), CommentID: comment.ID}}
			if got := told.Dispatched[events.StatusChanged](); !slices.Equal(got, wantChanged) {
				t.Errorf("listeners heard %+v, want %+v", got, wantChanged)
			}
		})
	}
}

func TestASentReplyHasTheMomentOfItsResolution(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	report := d.report(models.Report{})
	reply := d.prepared(models.PreparedReply{ReportID: report.ID})

	d.must(d.replies.Send(d.Context(), reply, reply.Fingerprint(), d.omar.Ref(), models.ViaBoard))

	if sent, resolved := d.reply(reply).SentAt, d.stored(report).ResolvedAt; sent == nil || !same(sent, resolved) {
		t.Errorf("the reply was sent at %v, and the report was resolved at %v", sent, resolved)
	}
}

func TestReleasingAReply(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	report := d.stored(d.report(models.Report{}))
	draft := d.reply(d.prepared(models.PreparedReply{ReportID: report.ID}))
	if err := d.replies.Release(d.Context(), draft, models.ViaCommand); err != reports.ProblemOnlyDraft {
		t.Errorf("a draft gave %v, want %v", err, reports.ProblemOnlyDraft)
	}
	d.untouched(report, draft)

	approved := d.approved(models.PreparedReply{ReportID: d.report(models.Report{}).ID}, d.omar, models.ViaTerminal)
	// Whoever edits an approved reply approves the new text.
	d.must(d.replies.Edit(d.Context(), approved, approved.Fingerprint(), "Edited.", d.dana.Ref()))
	d.must(d.replies.Release(d.Context(), approved, models.ViaCommand))

	sent := d.reply(approved)
	if sent.State != models.ReplySent || sent.ApprovedBy != d.dana.Ref() || *sent.ApprovedVia != models.ViaBoard || *sent.SentVia != models.ViaCommand {
		t.Fatalf("the reply was stored as %+v", sent)
	}
	if comment := d.Find[models.Comment](*sent.CommentID); comment.Author != d.dana.Ref() || comment.Body != "Edited." {
		t.Errorf("the comment was stored as %+v", comment)
	}
}

func TestAnApprovalEndsWithTheRightsOfItsApprover(t *testing.T) {
	t.Parallel()
	for name, end := range map[string]func(d desk) error{
		"no developer any more": func(d desk) error {
			return model.Update(d.Context(), d.dana, db.Values{"is_developer": false})
		},
		"the account is gone": func(d desk) error {
			_, err := model.Destroy[testapp.User](d.Context(), d.dana.ID)

			return err
		},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			d := newDesk(t, testapp.New(t))
			report := d.report(models.Report{Status: models.StatusInProgress})
			approved := d.approved(models.PreparedReply{ReportID: report.ID, ImagePath: new("1/after.png")}, d.dana, models.ViaBoard)
			draft := d.prepared(models.PreparedReply{ReportID: d.report(models.Report{}).ID})
			d.must(end(d))
			told := d.events()

			for _, err := range []error{
				d.replies.Release(d.Context(), approved, models.ViaCommand),
				d.replies.Send(d.Context(), draft, draft.Fingerprint(), d.dana.Ref(), models.ViaBoard),
			} {
				if err != reports.ProblemApproverGone {
					t.Errorf("got %v, want %v", err, reports.ProblemApproverGone)
				}
			}

			for _, reply := range []models.PreparedReply{approved, draft} {
				if got := d.reply(reply); !isDraft(got) {
					t.Errorf("the reply was stored as %+v, want a draft again", got)
				}
			}
			if got := d.reply(approved); got.ImagePath == nil {
				t.Error("the draft lost its image")
			}
			if got := d.stored(report); got.Status != models.StatusInProgress {
				t.Errorf("the report is %s", got.Status)
			}
			d.AssertDatabaseEmpty("feedback_comments").AssertDatabaseEmpty("feedback_activities")
			told.AssertNothingDispatched()
		})
	}
}

func TestTheImageOfAReplyGoesToItsComment(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	report := d.report(models.Report{})
	reply := d.prepared(models.PreparedReply{
		ReportID: report.ID, ImagePath: new("1/after.png"), UploadTokenHash: new("a"), UploadExpiresAt: new(d.Now()),
	})

	d.must(d.replies.Send(d.Context(), reply, reply.Fingerprint(), d.omar.Ref(), models.ViaBoard))

	sent := d.reply(reply)
	d.AssertDatabaseHas("feedback_attachments", db.Values{
		"feedback_item_id": report.ID, "feedback_comment_id": *sent.CommentID, "disk": "local", "path": "1/after.png",
		"original_name": "after.png", "mime": "image/png", "size": *reply.ImageSize,
	})
	if !hasNoImage(sent) {
		t.Errorf("the reply still has its image or its upload: %+v", sent)
	}
	d.Disk("local").AssertExists("1/after.png")
}

func TestADiscardedReplyKeepsNoImage(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	reply := d.prepared(models.PreparedReply{
		ReportID: d.report(models.Report{}).ID, ImagePath: new("1/after.png"), UploadTokenHash: new("a"), UploadExpiresAt: new(d.Now()),
	})

	undone := db.Transaction(d.Context(), func(ctx context.Context) error {
		d.must(d.replies.Discard(ctx, reply, reply.Fingerprint()))

		return errDeaf
	})
	if !errors.Is(undone, errDeaf) {
		t.Fatal(undone)
	}
	d.Disk("local").AssertExists("1/after.png")

	d.must(d.replies.Discard(d.Context(), reply, reply.Fingerprint()))
	if got := d.reply(reply); !isDiscarded(got) {
		t.Errorf("the reply was stored as %+v, want it discarded", got)
	}
	d.Disk("local").AssertMissing("1/after.png")
	d.AssertNothingReported()
}

func TestADiskThatIsGoneKeepsNoReplyWaiting(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	reply := d.prepared(models.PreparedReply{ReportID: d.report(models.Report{}).ID, ImagePath: new("1/after.png")})
	d.must(model.Update(d.Context(), &reply, db.Values{"image_disk": "attic"}))

	d.must(d.replies.Discard(d.Context(), reply, reply.Fingerprint()))

	if got := d.reply(reply); !isDiscarded(got) {
		t.Errorf("the reply was stored as %+v, want it discarded", got)
	}
	d.AssertReported(files.ErrNoDisk)
}

func TestReturningTheApprovalsOfAKey(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	approved := func(key int64, via models.Via, state models.ReplyState) models.PreparedReply {
		return d.prepared(models.PreparedReply{
			ReportID: d.report(models.Report{}).ID, AgentKeyID: &key, State: state,
			ApprovedBy: d.omar.Ref(), ApprovedVia: &via, ApprovedAt: new(d.Now()),
		})
	}
	byKey := []models.PreparedReply{
		approved(7, models.ViaTerminal, models.ReplyApproved),
		approved(7, models.ViaTerminal, models.ReplyApproved),
	}
	others := []models.PreparedReply{
		approved(7, models.ViaBoard, models.ReplyApproved),
		approved(7, models.ViaTerminal, models.ReplySent),
		approved(7, models.ViaTerminal, models.ReplyDiscarded),
		approved(8, models.ViaTerminal, models.ReplyApproved),
	}

	returned, err := d.replies.ReturnToDraft(d.Context(), 7)

	if returned != 2 || err != nil {
		t.Errorf("returned %d and %v, want 2", returned, err)
	}
	for _, reply := range byKey {
		if got := d.reply(reply); !isDraft(got) {
			t.Errorf("the reply was stored as %+v, want a draft", got)
		}
	}
	for _, reply := range others {
		if got := d.reply(reply); got.Fingerprint() != reply.Fingerprint() {
			t.Errorf("the reply was stored as %+v, want %+v", got, reply)
		}
	}
}

func TestABusyReplyStaysApprovedAndIsReported(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		var reported []error
		d := newDesk(t, testapp.New(t, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
			options.Errors.Report = func(_ context.Context, err error) { reported = append(reported, err) }
		})))
		approved := func() models.PreparedReply {
			return d.approved(models.PreparedReply{ReportID: d.report(models.Report{}).ID, AgentKeyID: new(int64(7))}, d.omar, models.ViaTerminal)
		}
		busy, free := approved(), approved()
		if held, err := cache.Lock(fmt.Sprintf("feedback-board:prepared:%d", busy.ReportID), time.Hour).Acquire(d.Context()); !held || err != nil {
			t.Fatal("the lock is not free", err)
		}

		returned, err := d.replies.ReturnToDraft(d.Context(), 7)

		if returned != 1 || err != nil {
			t.Errorf("returned %d and %v, want 1", returned, err)
		}
		if got := d.reply(busy); got.State != models.ReplyApproved {
			t.Errorf("the busy reply was stored as %+v, want an approved one", got)
		}
		if got := d.reply(free); !isDraft(got) {
			t.Errorf("the free reply was stored as %+v, want a draft", got)
		}
		if len(reported) != 1 {
			t.Errorf("reported %v, want one error for the busy reply", reported)
		}
	})
}

func TestEndingAReportDiscardsItsReply(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	for _, status := range models.Statuses {
		report := d.report(models.Report{Status: models.StatusInReview})
		reply := d.prepared(models.PreparedReply{ReportID: report.ID, ImagePath: new("1/after.png")})

		d.move(report, status, d.omar)

		if got := d.reply(reply); status.Open() && !isDraft(got) || !status.Open() && !isDiscarded(got) {
			t.Errorf("%s: the reply was stored as %+v", status, got)
		}
		if !status.Open() {
			d.Disk("local").AssertMissing("1/after.png")
		}
	}
}

func TestWhichReplyWaits(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	open, ended, without := d.report(models.Report{}), d.report(models.Report{Status: models.StatusResolved}), d.report(models.Report{})
	d.prepared(models.PreparedReply{ReportID: open.ID})
	newest := d.approved(models.PreparedReply{ReportID: open.ID}, d.omar, models.ViaBoard)
	d.prepared(models.PreparedReply{ReportID: open.ID, State: models.ReplySent})
	d.prepared(models.PreparedReply{ReportID: ended.ID})
	d.prepared(models.PreparedReply{ReportID: without.ID, State: models.ReplyDiscarded})

	for name, test := range map[string]struct {
		replies reports.PreparedReplies
		report  models.Report
		want    int64
	}{
		"the newest one":               {d.replies, open, newest.ID},
		"none on an ended report":      {d.replies, ended, 0},
		"none that was discarded":      {d.replies, without, 0},
		"none while they are disabled": {reports.PreparedReplies{People: d.replies.People}, open, 0},
	} {
		waiting, err := test.replies.Waiting(d.Context(), test.report)
		d.must(err)
		if test.want == 0 && waiting != nil || test.want != 0 && (waiting == nil || waiting.ID != test.want) {
			t.Errorf("%s: %+v waits, want reply %d", name, waiting, test.want)
		}
	}
}

func TestEveryoneTakesTurns(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		d := newDesk(t, testapp.New(t))
		report := d.stored(d.report(models.Report{}))
		reply := d.reply(d.prepared(models.PreparedReply{ReportID: report.ID}))
		held, err := cache.Lock(fmt.Sprintf("feedback-board:prepared:%d", report.ID), time.Hour).Acquire(d.Context())
		if !held || err != nil {
			t.Fatal("the lock is not free", err)
		}

		waiting := maps.Clone(acts)
		waiting["prepare"] = func(d desk, _ models.PreparedReply, _ string) error {
			_, err := d.replies.Prepare(d.Context(), report.ID, laptop(d.omar), reports.AgentReply{Outcome: models.StatusResolved, Body: "Fixed."})

			return err
		}
		waiting["release"] = func(d desk, reply models.PreparedReply, _ string) error {
			return d.replies.Release(d.Context(), reply, models.ViaCommand)
		}
		waiting["end the report"] = func(d desk, _ models.PreparedReply, _ string) error {
			return reports.ChangeStatus(d.Context(), report.ID, reports.Move{To: models.StatusClosed}, d.dana.Ref())
		}
		for name, act := range waiting {
			start := time.Now()
			if _, busy := errors.AsType[*cache.LockTimeoutError](act(d, reply, reply.Fingerprint())); !busy {
				t.Errorf("%s did not wait for the other", name)
			}
			if waited := time.Since(start); waited != 5*time.Second {
				t.Errorf("%s waited %s, want 5s", name, waited)
			}
		}
		d.untouched(report, reply)

		// A report that goes on keeps its reply, so nobody has to wait.
		d.move(report, models.StatusInReview, d.omar)
	})
}
