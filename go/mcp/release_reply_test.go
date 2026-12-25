package mcp_test

import (
	"fmt"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/mailtest"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func TestReleasingAReplyFromTheTerminal(t *testing.T) {
	t.Parallel()
	a := newSender(t)
	report := a.report(models.Report{Status: models.StatusInProgress})
	a.approved(report, a.omar, models.ViaTerminal)
	sent := mailtest.New(a.Client)

	got := a.says("release_reply", args{"id": report.ID})

	if want := fmt.Sprintf("Reply sent to the reporter; report %d is resolved.", report.ID); got != want {
		t.Errorf("the answer is %q, want %q", got, want)
	}
	reply := a.reply(report)
	if reply.State != models.ReplySent || *reply.SentVia != models.ViaTerminal || *reply.ApprovedVia != models.ViaTerminal {
		t.Errorf("the reply was stored as %+v", reply)
	}
	if comments := a.comments(report); len(comments) != 1 || comments[0].Author != a.omar.Ref() || comments[0].IsInternal {
		t.Errorf("the reporter got %+v", comments)
	}
	if stored := a.stored(report); stored.Status != models.StatusResolved {
		t.Errorf("the report is %s, want resolved", stored.Status)
	}
	if emails := sent.Emails(); len(emails) != 1 || !emails[0].HasTo(a.lena.Email) {
		t.Errorf("%d mails were sent, want one to the reporter", len(emails))
	}
}

func TestAReleasedReplyIsWhatADeveloperApproved(t *testing.T) {
	t.Parallel()
	a := newSender(t)
	dana := testapp.CreateUser(t, a.Client, testapp.User{Name: "Dana", IsDeveloper: true})
	report := a.report(models.Report{})
	a.prepared(models.PreparedReply{
		ReportID: report.ID, State: models.ReplyApproved, Body: "Fixed, see https://docs.example/x", ImagePath: new("1/after.png"),
		ApprovedBy: dana.Ref(), ApprovedVia: new(models.ViaBoard), ApprovedAt: &noon,
	})

	a.says("release_reply", args{"id": report.ID})

	comments := a.comments(report)
	if len(comments) != 1 || comments[0].Body != "Fixed, see https://docs.example/x" || comments[0].Author != dana.Ref() {
		t.Fatalf("the reporter got %+v", comments)
	}
	image, err := model.Query[models.Attachment]().WhereEq("feedback_comment_id", comments[0].ID).Sole(a.Context())
	if err != nil {
		t.Fatal(err)
	}
	if image.Path != "1/after.png" || image.OriginalName != "after.png" {
		t.Errorf("the reporter got the image %+v", image)
	}
	if reply := a.reply(report); *reply.SentVia != models.ViaTerminal {
		t.Errorf("the reply was stored as %+v", reply)
	}
}

func TestReleasingNeedsTheKeyTheSettingAndTheClient(t *testing.T) {
	t.Parallel()

	for name, test := range map[string]struct {
		level    models.Level
		outcomes string
		client   string
	}{
		"a key for drafts":  {models.LevelDrafts, "send", "claude-code"},
		"an app for drafts": {models.LevelSend, "drafts", "claude-code"},
		"another client":    {models.LevelSend, "send", "other-client"},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			a := newAgent(t, test.level, withAgents(test.outcomes)).through(test.client, "2.1.353")
			report := a.report(models.Report{})
			a.approved(report, a.omar, models.ViaTerminal)

			a.assertRefused("This key or client cannot send replies. Tell the developer to press \"Fix is live\" on the card: "+onBoard(report),
				"release_reply", args{"id": report.ID})

			if reply := a.reply(report); reply.State != models.ReplyApproved {
				t.Errorf("the reply was stored as %+v, want an approved one", reply)
			}
			a.AssertDatabaseCount("feedback_comments", 0)
		})
	}
}

func TestAKeyThatCannotSendHearsWhatTheCardOffers(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelDrafts, withAgents("send")).through("claude-code", "2.1.353")
	without, drafted, approved := a.report(models.Report{}), a.report(models.Report{}), a.report(models.Report{})
	a.prepared(models.PreparedReply{ReportID: drafted.ID})
	a.approved(approved, a.omar, models.ViaBoard)

	for id, want := range map[int64]string{
		without.ID:  fmt.Sprintf("Report %d has no approved reply waiting.", without.ID),
		drafted.ID:  fmt.Sprintf("Report %d has a draft that nobody approved yet. Tell the developer to review and send it from the board: %s", drafted.ID, onBoard(drafted)),
		approved.ID: "This key or client cannot send replies. Tell the developer to press \"Fix is live\" on the card: " + onBoard(approved),
	} {
		a.assertRefused(want, "release_reply", args{"id": id})
	}
	a.AssertDatabaseCount("feedback_comments", 0)
}

func TestNothingToRelease(t *testing.T) {
	t.Parallel()
	a := newSender(t)
	without, drafted, ended := a.report(models.Report{}), a.report(models.Report{}), a.report(models.Report{Status: models.StatusClosed})
	a.prepared(models.PreparedReply{ReportID: without.ID, State: models.ReplyDiscarded})
	a.prepared(models.PreparedReply{ReportID: drafted.ID})
	a.approved(ended, a.omar, models.ViaTerminal)

	for _, report := range []models.Report{without, ended} {
		a.assertRefused(fmt.Sprintf("Report %d has no approved reply waiting.", report.ID), "release_reply", args{"id": report.ID})
	}
	a.assertRefused(fmt.Sprintf("Report %d has a draft that nobody approved yet. Tell the developer to review and send it from the board: %s", drafted.ID, onBoard(drafted)),
		"release_reply", args{"id": drafted.ID})
	a.assertRefused("Report 999999 was not found.", "release_reply", args{"id": 999999})

	if reply := a.reply(drafted); reply.State != models.ReplyDraft {
		t.Errorf("the draft was stored as %+v", reply)
	}
	a.AssertDatabaseCount("feedback_comments", 0)
}

func TestTheApprovalOfSomeoneWhoLostTheBoardEnds(t *testing.T) {
	t.Parallel()
	a := newSender(t)
	dana := testapp.CreateUser(t, a.Client, testapp.User{Name: "Dana", IsDeveloper: true})
	report := a.report(models.Report{})
	a.approved(report, dana, models.ViaBoard)
	update(t, a.Client, dana, db.Values{"is_developer": false})

	a.assertRefused(fmt.Sprintf("The person who approved the reply on report %d can no longer manage the board, so it went back to a draft. "+
		"Tell the developer to review and send it from the board: %s", report.ID, onBoard(report)), "release_reply", args{"id": report.ID})

	if reply := a.reply(report); reply.State != models.ReplyDraft || reply.ApprovedBy != (models.UserRef{}) || reply.ApprovedAt != nil {
		t.Errorf("the reply was stored as %+v, want a draft", reply)
	}
	a.AssertDatabaseCount("feedback_comments", 0)
}
