package handlers_test

import (
	"context"
	"fmt"
	"strings"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/webtest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

var acts = []string{"send", "approve", "edit", "discard"}

// decide does the act on the reply that has the fingerprint, with new words for an edit.
func (d desk) decide(report models.Report, act, fingerprint string) *webtest.Response {
	d.t.Helper()
	body := map[string]any{"fingerprint": fingerprint}
	if act == "edit" {
		body["body"] = "Fixed in the next version."
	}

	return d.change(report, "/prepared/"+act, body)
}

// assertRefused wants the report as it is now beside the reason.
func assertRefused(t *testing.T, res *webtest.Response, code, message string) developerReport {
	t.Helper()
	res.AssertConflict().AssertJSON(map[string]any{"code": code, "message": message})

	return developerReportOf(t, res)
}

const gone = "This reply is no longer waiting."

func TestSendingAPreparedReply(t *testing.T) {
	t.Parallel()
	desk := newDesk(t, withOutcomes())
	desk.TravelTo(noon)
	report := desk.report(models.Report{})
	desk.prepared(models.PreparedReply{ReportID: report.ID, Body: "Fixed. Try again.", ImagePath: new("feedback-board/prepared/after.png")})
	told := desk.told()

	shown := desk.open(desk.omar, report).Prepared
	sent := developerReportOf(t, desk.decide(report, "send", shown.Fingerprint).AssertOK())

	if sent.Status != models.StatusResolved || sent.Prepared != nil || len(sent.Feed) != 2 {
		t.Fatalf("the report is %+v, want it resolved with one comment", sent)
	}
	comment := sent.Feed[0]
	if comment.Role != models.RoleDeveloper || textOf(comment.Name) != "Omar" || comment.Body != "Fixed. Try again." || comment.Internal || len(comment.Attachments) != 1 {
		t.Errorf("the comment is %+v, want the reply with its image, as an answer of Omar", comment)
	}
	if comment.WrittenBy == nil || textOf(comment.WrittenBy.Name) != "Dana" || comment.WrittenBy.Key != "Laptop" {
		t.Errorf("the comment was written by %+v, want Dana's key", comment.WrittenBy)
	}
	if card := desk.card(desk.omar, report); card.Prepared || card.Replies != 1 {
		t.Errorf("the card is %+v, want one reply and none prepared", card)
	}
	if opened := openReport(t, desk.ActingAs(desk.lena), report); textOf(opened.AskedAt) == "" || len(opened.Comments) != 1 {
		t.Errorf("the reporter sees %+v, want the reply and the question", opened)
	}
	want := events.StatusChanged{ReportID: report.ID, From: "new", To: "resolved", ActorID: desk.omar.AuthIdentifier(), CommentID: comment.ID}
	if got := told.Dispatched[events.StatusChanged](); len(got) != 1 || got[0] != want {
		t.Errorf("listeners heard %+v, want %+v", got, want)
	}
}

func TestApprovingAPreparedReply(t *testing.T) {
	t.Parallel()
	desk := newDesk(t, withOutcomes())
	report := desk.report(models.Report{})
	desk.prepared(models.PreparedReply{ReportID: report.ID})

	draft := desk.open(desk.omar, report).Prepared
	approved := developerReportOf(t, desk.decide(report, "approve", draft.Fingerprint).AssertOK())

	if approved.Status != models.StatusInProgress || approved.Prepared == nil {
		t.Fatalf("the report is %+v, want it in progress with its reply", approved)
	}
	if reply := approved.Prepared; reply.State != models.ReplyApproved || textOf(reply.ApprovedBy) != "Omar" || reply.Fingerprint == draft.Fingerprint {
		t.Errorf("the reply is %+v, want it approved by Omar, with another fingerprint", reply)
	}
	desk.AssertDatabaseEmpty("feedback_comments")
	if card := desk.card(desk.dana, report); !card.Prepared {
		t.Errorf("the card is %+v, want its reply to wait", card)
	}
}

func TestEditingAPreparedReply(t *testing.T) {
	t.Parallel()
	desk := newDesk(t, withOutcomes(func(cfg *feedbackboard.Config) { cfg.MCP.ReplyMaxChars = 5 }))
	report := desk.report(models.Report{})
	desk.prepared(models.PreparedReply{ReportID: report.ID, State: models.ReplyApproved, ApprovedBy: desk.dana.Ref()})
	shown := desk.open(desk.omar, report).Prepared
	edit := func(body any) *webtest.Response {
		return desk.change(report, "/prepared/edit", map[string]any{"fingerprint": shown.Fingerprint, "body": body})
	}

	for _, body := range []any{nil, "", "  ", strings.Repeat("a", 6), []string{"a"}} {
		onlyInvalid(t, edit(body), "body")
	}
	onlyInvalid(t, desk.change(report, "/prepared/edit", map[string]any{"fingerprint": shown.Fingerprint}), "body")
	if after := desk.open(desk.omar, report).Prepared; after.Fingerprint != shown.Fingerprint {
		t.Errorf("the reply became %+v, want it as it was", after)
	}

	edited := developerReportOf(t, edit("  مرحبا  ").AssertOK()).Prepared
	if edited.Body != "مرحبا" || edited.State != models.ReplyApproved || textOf(edited.ApprovedBy) != "Omar" || edited.Fingerprint == shown.Fingerprint {
		t.Errorf("the reply became %+v, want the new words, approved by Omar who wrote them", edited)
	}
}

func TestDiscardingAPreparedReply(t *testing.T) {
	t.Parallel()
	desk := newDesk(t, withOutcomes())
	report := desk.report(models.Report{})
	reply := desk.prepared(models.PreparedReply{ReportID: report.ID, ImagePath: new("feedback-board/prepared/after.png")})

	left := developerReportOf(t, desk.decide(report, "discard", desk.open(desk.omar, report).Prepared.Fingerprint).AssertOK())

	if left.Prepared != nil || left.Status != models.StatusNew || len(left.Feed) != 0 {
		t.Errorf("the report is %+v, want it as it was, without a reply", left)
	}
	desk.AssertDatabaseHas("feedback_prepared_replies", map[string]any{"id": reply.ID, "state": "discarded"}).AssertDatabaseEmpty("feedback_comments")
	desk.Disk("local").AssertMissing(*reply.ImagePath)
}

func TestADecisionNamesTheReplyThatWasShown(t *testing.T) {
	t.Parallel()
	desk := newDesk(t, withOutcomes())
	report := desk.report(models.Report{})
	desk.prepared(models.PreparedReply{ReportID: report.ID})

	for _, act := range acts {
		t.Run(act, func(t *testing.T) {
			for _, fingerprint := range []any{nil, "", []string{"a"}} {
				onlyInvalid(t, desk.change(report, "/prepared/"+act, map[string]any{"fingerprint": fingerprint, "body": "Fixed."}), "fingerprint")
			}
			shown := assertRefused(t, desk.decide(report, act, "an older one"), "changed", "This reply changed since it was shown. Review it again.")
			if shown.Prepared == nil || shown.Status != models.StatusNew {
				t.Errorf("the refusal has %+v, want the reply still waiting", shown)
			}
		})
	}
	desk.AssertDatabaseEmpty("feedback_comments")
}

func TestAReplyThatAColleagueChanged(t *testing.T) {
	t.Parallel()
	for _, act := range acts {
		t.Run(act, func(t *testing.T) {
			t.Parallel()
			desk := newDesk(t, withOutcomes())
			report := desk.report(models.Report{})
			desk.prepared(models.PreparedReply{ReportID: report.ID})
			shown := desk.open(desk.omar, report).Prepared
			desk.ActingAs(desk.dana).PostJSON(developerPath(report)+"/prepared/edit", map[string]any{"fingerprint": shown.Fingerprint, "body": "Not yet."}).AssertOK()

			now := assertRefused(t, desk.decide(report, act, shown.Fingerprint), "changed", "This reply changed since it was shown. Review it again.").Prepared
			if now == nil || now.Body != "Not yet." {
				t.Fatalf("the refusal has %+v, want the new words", now)
			}
			desk.decide(report, act, now.Fingerprint).AssertOK()
		})
	}
}

func TestAReplyThatNoLongerWaits(t *testing.T) {
	t.Parallel()
	for name, test := range map[string]struct {
		end    func(desk desk, report models.Report, fingerprint string)
		status models.Status
	}{
		"as a colleague sent it": {func(desk desk, report models.Report, fingerprint string) {
			desk.ActingAs(desk.dana).PostJSON(developerPath(report)+"/prepared/send", map[string]any{"fingerprint": fingerprint}).AssertOK()
		}, models.StatusResolved},
		"as a colleague threw it away": {func(desk desk, report models.Report, fingerprint string) {
			desk.ActingAs(desk.dana).PostJSON(developerPath(report)+"/prepared/discard", map[string]any{"fingerprint": fingerprint}).AssertOK()
		}, models.StatusNew},
		"as its report has ended": {func(desk desk, report models.Report, _ string) {
			desk.ActingAs(desk.dana).PostJSON(developerPath(report)+"/status", map[string]any{"status": "closed", "shown": "new"}).AssertOK()
		}, models.StatusClosed},
	} {
		for _, act := range acts {
			t.Run(act+" "+name, func(t *testing.T) {
				t.Parallel()
				desk := newDesk(t, withOutcomes())
				report := desk.report(models.Report{})
				desk.prepared(models.PreparedReply{ReportID: report.ID})
				fingerprint := desk.open(desk.omar, report).Prepared.Fingerprint
				test.end(desk, report, fingerprint)
				before := len(commentsOf(t, desk.Client, report))

				after := assertRefused(t, desk.decide(report, act, fingerprint), "gone", gone)

				if after.Status != test.status || after.Prepared != nil {
					t.Errorf("the refusal has %+v, want the report %s", after, test.status)
				}
				if now := len(commentsOf(t, desk.Client, report)); now != before {
					t.Errorf("the report has %d comments, want %d", now, before)
				}
			})
		}
	}
}

func TestNoReplyWaitsWhileOutcomesAreOff(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})
	reply := desk.prepared(models.PreparedReply{ReportID: report.ID, ImagePath: new("feedback-board/prepared/after.png")})

	if shown := desk.open(desk.omar, report); shown.Prepared != nil || desk.card(desk.omar, report).Prepared {
		t.Errorf("the report shows %+v, want no reply", shown.Prepared)
	}
	for _, act := range acts {
		assertRefused(t, desk.decide(report, act, reply.Fingerprint()), "gone", gone)
	}
	desk.ActingAs(desk.omar).Get(imagePath(reply)).AssertNotFound()
	desk.AssertDatabaseHas("feedback_prepared_replies", map[string]any{"id": reply.ID, "state": "draft"}).AssertDatabaseEmpty("feedback_comments")
}

func TestADecisionDuringAnother(t *testing.T) {
	t.Parallel()
	desk := newDesk(t, withOutcomes(), withBusyReplies)
	report := desk.report(models.Report{})
	reply := desk.prepared(models.PreparedReply{ReportID: report.ID})

	for _, act := range acts {
		shown := assertRefused(t, desk.decide(report, act, reply.Fingerprint()), "busy", "Another change to this reply is in progress. Try again in a moment.")
		if shown.Prepared == nil || shown.Prepared.Fingerprint != reply.Fingerprint() || shown.Status != models.StatusNew {
			t.Errorf("%s: the refusal has %+v, want the reply as it was", act, shown)
		}
	}
	desk.AssertDatabaseEmpty("feedback_comments").AssertDatabaseEmpty("feedback_activities")
}

func TestAnApproverWhoStopsBeingADeveloper(t *testing.T) {
	t.Parallel()
	var stop func()
	desk := newDesk(t, withOutcomes(), laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.QueryListener = func(_ context.Context, query db.ExecutedQuery) {
			if work := stop; work != nil && strings.Contains(query.SQL, "feedback_prepared_replies") {
				stop = nil
				work()
			}
		}
	}))
	report := desk.report(models.Report{})
	reply := desk.prepared(models.PreparedReply{ReportID: report.ID})
	// Between the check of the request and the sending of the reply.
	stop = func() {
		if err := model.Update(desk.Context(), desk.omar, db.Values{"is_developer": false}); err != nil {
			t.Error(err)
		}
	}

	refused := desk.decide(report, "send", reply.Fingerprint()).AssertConflict().
		AssertJSON(map[string]any{"code": "approver_gone", "message": "The person who approved this reply is no longer a developer. Review it again."})

	if shown := developerReportOf(t, refused); shown.Status != models.StatusNew || shown.Prepared == nil || shown.Prepared.State != models.ReplyDraft {
		t.Errorf("the refusal has %+v, want a draft of a new report", shown)
	}
	desk.AssertDatabaseEmpty("feedback_comments")
}

func imagePath(reply models.PreparedReply) string {
	return fmt.Sprintf("%s/prepared-replies/%d/image", boardPath, reply.ID)
}

func TestTheImageOfAPreparedReply(t *testing.T) {
	t.Parallel()
	desk := newDesk(t, withOutcomes())
	report := desk.report(models.Report{})
	reply := desk.prepared(models.PreparedReply{ReportID: report.ID, ImagePath: new("feedback-board/prepared/after.png")})

	address := textOf(desk.open(desk.omar, report).Prepared.ImageURL)
	if !strings.Contains(address, imagePath(reply)+"?v=") {
		t.Errorf("the image is at %s", address)
	}
	shown := desk.ActingAs(desk.omar).Get(address).AssertOK().
		AssertHeader("Content-Type", "image/png").
		AssertHeader("Content-Disposition", "inline; filename=after.png").
		AssertHeader("X-Content-Type-Options", "nosniff").
		AssertHeader("Content-Security-Policy", "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox").
		AssertHeader("Cache-Control", "private, no-store")
	desk.Disk("local").AssertContents(*reply.ImagePath, shown.Body)

	desk.WithoutRedirects().Get(address).AssertRedirectToRoute("login")
	desk.ActingAs(desk.lena).Get(address).AssertForbidden()
	desk.ActingAs(desk.lena).Get(imagePath(models.PreparedReply{ID: reply.ID + 1})).AssertForbidden()
	desk.ActingAs(desk.omar).Get(imagePath(models.PreparedReply{ID: reply.ID + 1})).AssertNotFound()
}

func TestAPreparedReplyWithoutAnImageToShow(t *testing.T) {
	t.Parallel()
	desk := newDesk(t, withOutcomes())
	report := desk.report(models.Report{})
	reply := desk.prepared(models.PreparedReply{ReportID: report.ID})
	open := func(change db.Values) *webtest.Response {
		t.Helper()
		if err := model.Update(desk.Context(), &reply, change); err != nil {
			t.Fatal(err)
		}

		return desk.ActingAs(desk.omar).Get(imagePath(reply))
	}

	if shown := desk.open(desk.omar, report).Prepared; shown.ImageURL != nil {
		t.Errorf("the image is at %s, want none", *shown.ImageURL)
	}
	open(db.Values{"body": "Without one."}).AssertNotFound()
	image := db.Values{"image_disk": "local", "image_path": "feedback-board/gone.png", "image_name": "a.png", "image_mime": "image/png", "image_size": 3}
	open(image).AssertNotFound()
	if err := desk.Disk("local").Put(desk.Context(), "feedback-board/gone.png", []byte("abc")); err != nil {
		t.Fatal(err)
	}
	open(db.Values{"body": "With one."}).AssertOK()
	open(db.Values{"image_name": "a.html"}).AssertNotFound()
	open(db.Values{"image_name": "a.svg", "image_mime": "image/svg+xml"}).AssertNotFound()
	open(db.Values{"image_name": "a.png", "image_mime": "text/html"}).AssertNotFound()
	open(db.Values{"image_mime": "image/png", "image_disk": "old"}).AssertNotFound()
	desk.AssertReported(files.ErrNoDisk)
}
