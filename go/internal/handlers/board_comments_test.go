package handlers_test

import (
	"fmt"
	"net/url"
	"slices"
	"strings"
	"testing"
	"time"

	"go.laravel.com/webtest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

type addedComment struct {
	CommentID int64 `json:"comment_id"`
	Report    developerReport
}

func addedCommentOf(t *testing.T, sent *webtest.Response) addedComment {
	t.Helper()
	var answer struct{ Data addedComment }
	decode(t, sent.AssertCreated().Body, &answer)

	return answer.Data
}

// commentWithFile sends the comment as the form of the screen does.
func (d desk) commentWithFile(report models.Report, fields url.Values, files ...webtest.File) *webtest.Response {
	d.t.Helper()

	return d.ActingAs(d.omar).WithHeader("Accept", "application/json").Upload(developerPath(report)+"/comments", fields, files...)
}

func TestADeveloperAnswersTheReporter(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	desk.TravelTo(noon)
	report := desk.report(models.Report{CreatedAt: noon.Add(-time.Hour), UpdatedAt: noon.Add(-time.Hour)})
	told := desk.told()

	added := addedCommentOf(t, desk.change(report, "/comments", map[string]any{
		"body": "  Which page is it?  ", "internal": false, "author_role": "reporter", "status": "resolved",
	}))

	stored := commentsOf(t, desk.Client, report)[0]
	if stored.Body != "Which page is it?" || stored.IsInternal || stored.AuthorRole != models.RoleDeveloper || stored.Author != desk.omar.Ref() {
		t.Errorf("the comment was stored as %+v", stored)
	}
	first := added.Report.Feed[0]
	if added.CommentID != stored.ID || first.ID != stored.ID || first.Kind != "comment" || textOf(first.Name) != "Omar" || first.Role != models.RoleDeveloper {
		t.Errorf("the answer has comment %d, and its feed starts with %+v", added.CommentID, first)
	}
	if after := desk.Find[models.Report](report.ID); after.Status != models.StatusNew || after.ReporterActivityAt == nil || !after.ReporterActivityAt.Equal(noon) {
		t.Errorf("the report was stored as %+v", after)
	}
	if list := myReports(t, desk.ActingAs(desk.lena)); list[0] != (reportRow{ID: report.ID, Replies: 1, Unread: 1}) {
		t.Errorf("the reporter's list has %+v, want one unread reply", list)
	}
	if got, want := told.Dispatched[events.Replied](), []events.Replied{{ReportID: report.ID, CommentID: stored.ID}}; !slices.Equal(got, want) {
		t.Errorf("listeners heard %+v, want %+v", got, want)
	}
	desk.AssertDatabaseHas("feedback_reads", map[string]any{"feedback_item_id": report.ID, "reader_id": desk.omar.AuthIdentifier()})
}

func TestANoteIsForDevelopersOnly(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	desk.TravelTo(noon)
	active := noon.Add(-time.Hour)
	report := desk.report(models.Report{ReporterActivityAt: &active})
	told := desk.told()

	added := addedCommentOf(t, desk.commentWithFile(report, url.Values{"body": {"It is the cache."}, "internal": {"1"}}, screenshot("log.png")))

	if first := added.Report.Feed[0]; !first.Internal || first.Body != "It is the cache." || len(first.Attachments) != 1 {
		t.Errorf("the feed starts with %+v, want the note with its image", first)
	}
	if after := desk.Find[models.Report](report.ID); !after.ReporterActivityAt.Equal(active) {
		t.Errorf("the reporter has news since %s, want since %s", after.ReporterActivityAt, active)
	}
	if list := myReports(t, desk.ActingAs(desk.lena)); list[0] != (reportRow{ID: report.ID}) {
		t.Errorf("the reporter's list has %+v, want no reply", list)
	}
	if opened := openReport(t, desk.ActingAs(desk.lena), report); len(opened.Comments) != 0 {
		t.Errorf("the reporter reads %+v", opened.Comments)
	}
	want := []events.Replied{{ReportID: report.ID, CommentID: added.CommentID, Internal: true}}
	if got := told.Dispatched[events.Replied](); !slices.Equal(got, want) {
		t.Errorf("listeners heard %+v, want %+v", got, want)
	}
}

func TestACommentOfADeveloperMayBeAnImageAlone(t *testing.T) {
	t.Parallel()
	for name, fields := range map[string]url.Values{
		"without a text":     {"internal": {"0"}},
		"with an empty text": {"internal": {"0"}, "body": {"   "}},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			desk := newDesk(t)
			report := desk.report(models.Report{})

			added := addedCommentOf(t, desk.commentWithFile(report, fields, screenshot("after.png")))

			image := onlyFile(t, desk.Client)
			if image.ReportID != report.ID || image.CommentID == nil || *image.CommentID != added.CommentID {
				t.Errorf("the image was stored as %+v, want it in comment %d", image, added.CommentID)
			}
			desk.Disk("local").AssertExists(image.Path)
			if first := added.Report.Feed[0]; first.Body != "" || !slices.Equal(first.Attachments, []file{{image.ID}}) {
				t.Errorf("the feed starts with %+v, want an image without a text", first)
			}
			if added.Report.Cover != nil {
				t.Errorf("the report has the cover %+v, want none, as the image is not its own", added.Report.Cover)
			}
		})
	}
}

func TestTheFieldsOfADevelopersCommentAreChecked(t *testing.T) {
	t.Parallel()
	desk := newDesk(t, testapp.Configure(func(cfg *feedbackboard.Config) { cfg.Attachments.MaxKB = 2 }))
	report := desk.report(models.Report{})
	told := desk.told()

	for _, body := range []any{nil, "", "  \n "} {
		refused := desk.change(report, "/comments", map[string]any{"body": body, "internal": false})
		onlyInvalid(t, refused, "body")
		refused.AssertInvalidMessage("body", "Write a reply or attach an image.")
	}
	onlyInvalid(t, desk.change(report, "/comments", map[string]any{"body": []string{"a"}, "internal": false}), "body")
	onlyInvalid(t, desk.change(report, "/comments", map[string]any{"body": strings.Repeat("a", 16001), "internal": false}), "body")

	onlyInvalid(t, desk.change(report, "/comments", map[string]any{"body": "Hello"}), "internal")
	for _, internal := range []any{nil, "maybe", []bool{true}} {
		onlyInvalid(t, desk.change(report, "/comments", map[string]any{"body": "Hello", "internal": internal}), "internal")
	}

	for name, file := range map[string]webtest.File{
		"a document":  {Field: "file", Name: "a.pdf", Content: []byte("%PDF-1.4\n%%EOF")},
		"a drawing":   {Field: "file", Name: "a.svg", Content: []byte(`<svg xmlns="http://www.w3.org/2000/svg"/>`)},
		"a big image": {Field: "file", Name: "a.png", Content: slices.Concat(screenshot("a.png").Content, make([]byte, 3<<10))},
	} {
		t.Run(name, func(t *testing.T) {
			onlyInvalid(t, desk.commentWithFile(report, url.Values{"body": {"Hello"}, "internal": {"0"}}, file), "file")
		})
	}

	desk.AssertDatabaseEmpty("feedback_comments").AssertDatabaseEmpty("feedback_attachments").AssertDatabaseEmpty("feedback_reads")
	told.AssertNothingDispatched()
}

func TestADevelopersCommentWhoseImageCannotBeStored(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})
	if err := desk.Disk("local").Put(desk.Context(), fmt.Sprintf("feedback-board/%d", report.ID), nil); err != nil {
		t.Fatal(err)
	}
	told := desk.told()

	desk.commentWithFile(report, url.Values{"body": {"Like this."}, "internal": {"0"}}, screenshot("a.png")).AssertInternalServerError()

	desk.AssertDatabaseEmpty("feedback_comments").AssertDatabaseEmpty("feedback_attachments").AssertDatabaseEmpty("feedback_activities")
	told.AssertNothingDispatched()
}

func TestADevelopersCommentThatIsSentTwice(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report, other := desk.report(models.Report{}), desk.report(models.Report{})
	told := desk.told()
	send := func(developer *testapp.User, report models.Report) int64 {
		t.Helper()
		client := desk.ActingAs(developer).WithHeader("Idempotency-Key", "a1b2")

		return addedCommentOf(t, client.PostJSON(developerPath(report)+"/comments", map[string]any{"body": "Hello", "internal": false})).CommentID
	}

	first := send(desk.omar, report)
	if again := send(desk.omar, report); again != first {
		t.Errorf("the repeat made comment %d, want %d", again, first)
	}
	desk.AssertDatabaseCount("feedback_comments", 1)
	told.AssertDispatchedTimes[events.Replied](1)

	// The same key of another developer, and for another report, is another comment.
	if ids := []int64{first, send(desk.dana, report), send(desk.omar, other)}; ids[1] == first || ids[2] == first || ids[1] == ids[2] {
		t.Errorf("the comments are %v, want three", ids)
	}
	// A developer's own report takes their reply beside their comment.
	mine := testapp.CreateReport(t, desk.Client, desk.omar, models.Report{})
	comment := send(desk.omar, mine)
	reply := replyOf(t, desk.ActingAs(desk.omar).WithHeader("Idempotency-Key", "a1b2").PostJSON(repliesPath(mine), map[string]any{"body": "Hello"}))
	if reply.CommentID == comment {
		t.Error("the reply of a reporter was taken for the comment of a developer")
	}
}
