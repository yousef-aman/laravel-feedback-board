package handlers_test

import (
	"net/url"
	"os"
	"testing"

	"go.laravel.com/db"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

const broken = "Caf\xE9"

func TestATextThatIsNotUTF8IsRefused(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := resolved(t, client, lena)

	for name, test := range map[string]struct {
		path, field string
		form        url.Values
	}{
		"a title":               {reportsPath, "title", url.Values{"type": {"bug"}}},
		"a description":         {reportsPath, "description", url.Values{"type": {"bug"}, "title": {"Save fails"}}},
		"a reply":               {repliesPath(report), "body", url.Values{}},
		"a note with an answer": {reportPath(report) + "/answer", "note", url.Values{"fixed": {"0"}, "asked_at": {askedAt}}},
	} {
		t.Run(name, func(t *testing.T) {
			// As a form, since JSON is always UTF-8.
			test.form.Set(test.field, broken)
			onlyInvalid(t, client.ActingAs(lena).WithHeader("Accept", "application/json").Post(test.path, test.form), test.field)
		})
	}
	client.AssertDatabaseCount("feedback_items", 1).AssertDatabaseEmpty("feedback_comments")
}

func TestASavedTextThatIsBrokenIsStillShown(t *testing.T) {
	t.Parallel()
	if os.Getenv("DATABASE_URL") != "" {
		t.Skip("only SQLite stores such a text")
	}
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{Title: broken, Description: new(broken)})
	testapp.CreateComment(t, client, lena, models.Comment{ReportID: report.ID, Body: broken})
	file := createFile(t, client, models.Attachment{ReportID: report.ID, OriginalName: "a.png"})
	if _, err := db.Table("feedback_attachments").WhereEq("id", file.ID).Update(client.Context(), db.Values{"original_name": broken + ".png"}); err != nil {
		t.Fatal(err)
	}

	as := client.ActingAs(lena)
	as.GetJSON(reportsPath).AssertOK().AssertJSONPath("data.0.title", "Caf\uFFFD")
	as.GetJSON(reportPath(report)).AssertOK().
		AssertJSONPath("data.description", "Caf\uFFFD").
		AssertJSONPath("data.comments.0.body", "Caf\uFFFD").
		AssertJSONPath("data.attachments.0.name", "Caf\uFFFD.png")
}
