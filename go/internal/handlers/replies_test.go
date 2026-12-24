package handlers_test

import (
	"fmt"
	"net/url"
	"slices"
	"strings"
	"testing"
	"time"

	"go.laravel.com/eventtest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/webtest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func repliesPath(report models.Report) string {
	return reportPath(report) + "/replies"
}

// replyWithFile sends the reply as a form does.
func replyWithFile(client *laraveltest.Client, report models.Report, fields url.Values, files ...webtest.File) *webtest.Response {
	return client.WithHeader("Accept", "application/json").Upload(repliesPath(report), fields, files...)
}

type sentReply struct {
	CommentID int64 `json:"comment_id"`
	Report    reporterReport
}

func replyOf(t *testing.T, sent *webtest.Response) sentReply {
	t.Helper()
	var answer struct{ Data sentReply }
	decode(t, sent.AssertCreated().Body, &answer)

	return answer.Data
}

func commentsOf(t *testing.T, client *laraveltest.Client, report models.Report) []models.Comment {
	t.Helper()
	comments, err := model.Query[models.Comment]().WhereEq("feedback_item_id", report.ID).With("attachments").OrderBy("id").Get(client.Context())
	if err != nil {
		t.Fatal(err)
	}

	return comments
}

func TestAReplyIsStoredToldAndAnswered(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	client.TravelTo(noon)
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{Status: models.StatusInProgress, CreatedAt: noon.Add(-time.Hour), UpdatedAt: noon.Add(-time.Hour)})
	testapp.CreateComment(t, client, nil, models.Comment{ReportID: report.ID, AuthorRole: models.RoleAI})
	client.Travel(time.Minute)
	told := eventtest.New(client, eventtest.Only(events.Replied{}))

	// What a reporter may not decide is not read, whatever it holds.
	answer := replyOf(t, client.ActingAs(lena).PostJSON(repliesPath(report), map[string]any{
		"body": "It is the second page.", "internal": map[string]any{"a": 1}, "author_role": "developer", "status": "resolved",
	}))

	comment := commentsOf(t, client, report)[1]
	if comment.Body != "It is the second page." || comment.IsInternal || comment.AuthorRole != models.RoleReporter || comment.Author != lena.Ref() {
		t.Errorf("the reply was stored as %+v", comment)
	}
	if answer.CommentID != comment.ID || len(answer.Report.Comments) != 2 || !answer.Report.Comments[1].Mine {
		t.Errorf("the answer is %+v", answer)
	}
	if want := "2026-10-31T11:00:00+00:00"; answer.Report.ReadBefore != want {
		t.Errorf("the report was read before at %s, want %s", answer.Report.ReadBefore, want)
	}
	stored := client.Find[models.Report](report.ID)
	if want := noon.Add(time.Minute); !stored.ReporterActivityAt.Equal(want) || !stored.ReporterReadAt.Equal(want) || stored.Status != models.StatusInProgress {
		t.Errorf("the report was stored as %+v", stored)
	}
	if rows := myReports(t, client.ActingAs(lena)); rows[0].Unread != 0 || rows[0].Replies != 2 {
		t.Errorf("the list has %+v, want nothing unread", rows)
	}
	if got, want := told.Dispatched[events.Replied](), (events.Replied{ReportID: report.ID, CommentID: comment.ID}); len(got) != 1 || got[0] != want {
		t.Errorf("listeners heard %+v, want %+v once", got, want)
	}
}

func TestAReplyWithAnImage(t *testing.T) {
	t.Parallel()
	for name, test := range map[string]struct {
		fields url.Values
		body   string
	}{
		"with a text":       {url.Values{"body": {"Like this."}}, "Like this."},
		"without a text":    {nil, ""},
		"with an empty one": {url.Values{"body": {" "}}, ""},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			client := testapp.New(t)
			lena := testapp.CreateUser(t, client, testapp.User{})
			report := testapp.CreateReport(t, client, lena, models.Report{})
			told := eventtest.New(client, eventtest.Only(events.Replied{}))

			answer := replyOf(t, replyWithFile(client.ActingAs(lena), report, test.fields, screenshot("after.png")))

			comments := commentsOf(t, client, report)
			if len(comments) != 1 || comments[0].Body != test.body || len(comments[0].Attachments) != 1 || comments[0].Attachments[0].ReportID != report.ID {
				t.Fatalf("the reply was stored as %+v", comments)
			}
			if got := answer.Report.Comments[0].Attachments; !slices.Equal(got, []file{{comments[0].Attachments[0].ID}}) {
				t.Errorf("the reply was shown with the files %v", got)
			}
			if got := testapp.StoredFiles(t, client); len(got) != 1 {
				t.Errorf("the disk has %v", got)
			}
			told.AssertDispatchedTimes[events.Replied](1)
		})
	}
}

func TestAReplyNeedsATextOrAnImage(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	want := "Write a reply or attach an image."

	for _, body := range []map[string]any{{}, {"body": nil}, {"body": ""}, {"body": " \n "}, {"body": "\u00a0"}, {"file": nil}} {
		refused := client.ActingAs(lena).PostJSON(repliesPath(report), body)
		onlyInvalid(t, refused, "body")
		refused.AssertInvalidMessage("body", want).AssertJSONPath("message", want)
	}
	client.AssertDatabaseEmpty("feedback_comments")
}

func TestTheTextOfAReplyIsChecked(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	reply := func(body any) *webtest.Response {
		return client.ActingAs(lena).PostJSON(repliesPath(report), map[string]any{"body": body})
	}

	onlyInvalid(t, reply([]string{"a"}), "body")
	onlyInvalid(t, reply(strings.Repeat("a", 16001)), "body")
	client.AssertDatabaseEmpty("feedback_comments")
	reply(strings.Repeat("\U0001F600", 16000)).AssertCreated()
}

func TestAReplyTakesImagesOnly(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, testapp.Configure(func(cfg *feedbackboard.Config) {
		cfg.Attachments.MaxKB = 100
		cfg.Attachments.Extensions = append(cfg.Attachments.Extensions, "svg")
	}))
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	told := eventtest.New(client, eventtest.Only(events.Replied{}))

	for name, file := range map[string]webtest.File{
		"a document":      {Field: "file", Name: "a.pdf", Content: []byte("%PDF-1.4\n%%EOF")},
		"a drawing":       {Field: "file", Name: "a.svg", Content: []byte(`<svg xmlns="http://www.w3.org/2000/svg"/>`)},
		"a big image":     {Field: "file", Name: "a.png", Content: slices.Concat(screenshot("a.png").Content, make([]byte, 101<<10))},
		"an empty upload": {Field: "file", Name: "a.png"},
	} {
		t.Run(name, func(t *testing.T) {
			onlyInvalid(t, replyWithFile(client.ActingAs(lena), report, nil, file), "file")
		})
	}
	onlyInvalid(t, client.ActingAs(lena).PostJSON(repliesPath(report), map[string]any{"file": "a.png"}), "file")

	client.AssertDatabaseEmpty("feedback_comments")
	told.AssertNothingDispatched()
	if got := testapp.StoredFiles(t, client); len(got) != 0 {
		t.Errorf("the disk has %v", got)
	}
}

func TestAReplyWhoseImageCannotBeStored(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	inTheWay := fmt.Sprintf("feedback-board/%d", report.ID)
	if err := client.Disk("local").Put(client.Context(), inTheWay, nil); err != nil {
		t.Fatal(err)
	}
	told := eventtest.New(client, eventtest.Only(events.Replied{}))

	replyWithFile(client.ActingAs(lena), report, url.Values{"body": {"Like this."}}, screenshot("a.png")).AssertStatus(500)

	client.AssertDatabaseEmpty("feedback_comments").AssertDatabaseEmpty("feedback_attachments").AssertDatabaseEmpty("feedback_activities")
	told.AssertNothingDispatched()
	if stored := client.Find[models.Report](report.ID); stored.ReporterReadAt != nil {
		t.Error("the report was read")
	}
}
