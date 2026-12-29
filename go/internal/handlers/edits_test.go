package handlers_test

import (
	"fmt"
	"maps"
	"net/url"
	"slices"
	"strings"
	"testing"
	"time"

	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/webtest"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

const noonInJSON = "2026-10-31T12:00:00+00:00"

// newEdited is an app at noon with a report of Lena that was sent just now.
func newEdited(t *testing.T) (desk, models.Report) {
	t.Helper()
	desk := newDesk(t)
	desk.TravelTo(noon)

	return desk, desk.report(models.Report{Title: "Save", Description: new("It fails.")})
}

func editReport(client *laraveltest.Client, report models.Report, change map[string]any) *webtest.Response {
	body := map[string]any{"title": "Save fails", "description": "In **both** tabs.", "format": "markdown", "edited_at": nil}
	maps.Copy(body, change)

	return client.PostJSON(reportPath(report)+"/edit", body)
}

func editComment(client *laraveltest.Client, comment models.Comment, change map[string]any) *webtest.Response {
	body := map[string]any{"body": "Now **fixed**.", "format": "markdown", "edited_at": nil}
	maps.Copy(body, change)

	return client.PostJSON(fmt.Sprintf("%s/%d/edit", commentsPath, comment.ID), body)
}

func (d desk) storedComment(comment models.Comment) models.Comment {
	d.t.Helper()

	return d.Find[models.Comment](comment.ID)
}

func TestAReporterEditsTheirReport(t *testing.T) {
	t.Parallel()
	desk, report := newEdited(t)
	told := desk.told()

	editReport(desk.ActingAs(desk.lena), report, nil).AssertOK().AssertExactJSON(map[string]any{"data": map[string]any{
		"id": report.ID, "title": "Save fails", "description": "In **both** tabs.", "format": "markdown", "edited_at": noonInJSON, "attachments": []any{},
	}})

	desk.ActingAs(desk.lena).GetJSON(reportPath(report)).AssertJSONPath("data.edited_at", noonInJSON).AssertJSONPath("data.format", "markdown")
	desk.AssertDatabaseEmpty("feedback_activities")
	told.AssertNothingDispatched()
}

func TestAReportGoesBackToPlainText(t *testing.T) {
	t.Parallel()
	desk, report := newEdited(t)
	editReport(desk.ActingAs(desk.lena), report, nil).AssertOK()

	editReport(desk.ActingAs(desk.lena), report, map[string]any{"description": nil, "format": "plain", "edited_at": noonInJSON}).AssertOK()

	desk.AssertDatabaseHas("feedback_items", map[string]any{"id": report.ID, "description": nil, "description_format": nil})
}

func TestATextThatStayedTheSameIsNotEdited(t *testing.T) {
	t.Parallel()
	desk, report := newEdited(t)
	comment := desk.comment(desk.lena, models.Comment{ReportID: report.ID, Body: "Before"})

	editReport(desk.ActingAs(desk.lena), report, map[string]any{"title": "Save", "description": "It fails.", "format": "plain"}).
		AssertOK().AssertJSONPath("data.edited_at", nil)
	editComment(desk.ActingAs(desk.lena), comment, map[string]any{"body": "Before", "format": "plain"}).
		AssertOK().AssertJSONPath("data.edited_at", nil)
}

func TestPeopleEditTheirComments(t *testing.T) {
	t.Parallel()
	for name, test := range map[string]struct {
		byDeveloper, internal bool
	}{
		"the reply of a reporter":  {},
		"the reply of a developer": {byDeveloper: true},
		"an internal note":         {byDeveloper: true, internal: true},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			desk, report := newEdited(t)
			author := desk.lena
			if test.byDeveloper {
				author = desk.omar
			}
			comment := desk.comment(author, models.Comment{ReportID: report.ID, IsInternal: test.internal})
			told := desk.told()

			editComment(desk.ActingAs(author), comment, nil).AssertOK().AssertExactJSON(map[string]any{"data": map[string]any{
				"id": comment.ID, "body": "Now **fixed**.", "format": "markdown", "edited_at": noonInJSON, "attachments": []any{},
			}})

			if stored := desk.storedComment(comment); stored.IsInternal != test.internal || stored.Author != author.Ref() {
				t.Errorf("the comment was stored as %+v", stored)
			}
			desk.AssertDatabaseEmpty("feedback_activities")
			told.AssertNothingDispatched()
		})
	}
}

func TestWhoMayNotEdit(t *testing.T) {
	t.Parallel()
	desk, report := newEdited(t)
	ofOmar := desk.comment(desk.omar, models.Comment{ReportID: report.ID, Body: "Before"})
	ofAgent := desk.comment(desk.omar, models.Comment{ReportID: report.ID, Body: "Before", AuthorRole: models.RoleAI})
	ofLena := desk.comment(desk.lena, models.Comment{ReportID: report.ID, Body: "Before"})

	editReport(desk.Client, report, nil).AssertUnauthorized()
	editComment(desk.Client, ofLena, nil).AssertUnauthorized()
	editComment(desk.ActingAs(desk.lena), ofOmar, nil).AssertForbidden()
	for _, developer := range []*testapp.User{desk.omar, desk.dana} {
		editReport(desk.ActingAs(developer), report, nil).AssertForbidden()
		editComment(desk.ActingAs(developer), ofAgent, nil).AssertForbidden()
		editComment(desk.ActingAs(developer), ofLena, nil).AssertForbidden()
	}
	editComment(desk.ActingAs(desk.dana), ofOmar, nil).AssertForbidden()
	desk.omar.IsDeveloper = false
	editComment(desk.ActingAs(desk.omar), ofOmar, nil).AssertForbidden()

	editReport(desk.ActingAs(desk.lena), models.Report{ID: report.ID + 1}, nil).AssertNotFound()
	editComment(desk.ActingAs(desk.lena), models.Comment{ID: ofLena.ID + 1}, nil).AssertNotFound()
	desk.AssertDatabaseHas("feedback_items", map[string]any{"id": report.ID, "title": "Save"})
	if before, err := model.Query[models.Comment]().WhereEq("body", "Before").Count(desk.Context()); err != nil || before != 3 {
		t.Errorf("%d comments stayed as they were (%v), want 3", before, err)
	}
}

func TestTheTextsOfAnEndedReportStay(t *testing.T) {
	t.Parallel()
	for status, refused := range map[models.Status]bool{
		models.StatusClosed: true, models.StatusDeclined: true, models.StatusResolved: false, models.StatusInProgress: false,
	} {
		t.Run(string(status), func(t *testing.T) {
			t.Parallel()
			desk, report := newEdited(t)
			comment := desk.comment(desk.lena, models.Comment{ReportID: report.ID})
			set(t, desk.Client, report, db.Values{"status": status})
			lena := desk.ActingAs(desk.lena)

			lena.GetJSON(reportPath(report)).AssertJSONPath("data.editable", !refused).AssertJSONPath("data.comments.0.editable", !refused)
			for _, answer := range []*webtest.Response{editReport(lena, report, nil), editComment(lena, comment, nil)} {
				if refused {
					answer.AssertConflict().AssertJSONPath("code", "closed").AssertJSONPath("data.edited_at", nil)
				} else {
					answer.AssertOK()
				}
			}
		})
	}
}

func TestAnEditFromAnOldWindow(t *testing.T) {
	t.Parallel()
	desk, report := newEdited(t)
	comment := desk.comment(desk.lena, models.Comment{ReportID: report.ID})
	lena := desk.ActingAs(desk.lena)
	editComment(lena, comment, nil).AssertOK()
	editReport(lena, report, nil).AssertOK()

	editComment(lena, comment, map[string]any{"body": "Old window"}).AssertConflict().
		AssertJSONPath("code", "changed").AssertJSONPath("data.body", "Now **fixed**.")
	editReport(lena, report, map[string]any{"title": "Old window"}).AssertConflict().
		AssertJSONPath("code", "changed").AssertJSONPath("data.title", "Save fails")

	if got := desk.storedComment(comment).Body; got != "Now **fixed**." {
		t.Errorf("the comment says %q", got)
	}
	desk.AssertDatabaseHas("feedback_items", map[string]any{"id": report.ID, "title": "Save fails"})
}

func TestTwoEditsInOneSecondAreToldApart(t *testing.T) {
	t.Parallel()
	desk, report := newEdited(t)
	comment := desk.comment(desk.lena, models.Comment{ReportID: report.ID})
	lena := desk.ActingAs(desk.lena)

	for name, edit := range map[string]func(change map[string]any) *webtest.Response{
		"a report":  func(change map[string]any) *webtest.Response { return editReport(lena, report, change) },
		"a comment": func(change map[string]any) *webtest.Response { return editComment(lena, comment, change) },
	} {
		t.Run(name, func(t *testing.T) {
			edit(nil).AssertOK().AssertJSONPath("data.edited_at", noonInJSON)
			next := map[string]any{"title": "Second", "description": "Second", "body": "Second", "edited_at": noonInJSON}
			edit(next).AssertOK().AssertJSONPath("data.edited_at", "2026-10-31T12:00:01+00:00")

			edit(next).AssertConflict().AssertJSONPath("code", "changed")
		})
	}
}

func TestATextThatWasLeftOutIsNotAnEmptyOne(t *testing.T) {
	t.Parallel()
	desk, report := newEdited(t)
	comment := desk.comment(desk.lena, models.Comment{ReportID: report.ID, Body: "Before"})
	createFile(t, desk.Client, models.Attachment{ReportID: report.ID, CommentID: &comment.ID, OriginalName: "a.png", MIME: new("image/png")})
	lena := desk.ActingAs(desk.lena)

	onlyInvalid(t, lena.PostJSON(reportPath(report)+"/edit", map[string]any{"title": "New", "format": "plain", "edited_at": nil}), "description")
	onlyInvalid(t, lena.PostJSON(fmt.Sprintf("%s/%d/edit", commentsPath, comment.ID), map[string]any{"format": "plain", "edited_at": nil}), "body")

	desk.AssertDatabaseHas("feedback_items", map[string]any{"id": report.ID, "description": "It fails."})
	if got := desk.storedComment(comment).Body; got != "Before" {
		t.Errorf("the comment says %q", got)
	}
}

func TestTheFieldsOfAnEditAreChecked(t *testing.T) {
	t.Parallel()
	desk, report := newEdited(t)
	comment := desk.comment(desk.lena, models.Comment{ReportID: report.ID})
	lena := desk.ActingAs(desk.lena)

	for name, test := range map[string]struct {
		field string
		value any
	}{
		"no title":                      {"title", ""},
		"a title that is too long":      {"title", strings.Repeat("a", 256)},
		"a description that is no text": {"description", []string{"a"}},
		"a long description":            {"description", strings.Repeat("a", 16001)},
		"another format":                {"format", "html"},
		"no format":                     {"format", nil},
		"a time that is no text":        {"edited_at", map[string]any{"a": 1}},
	} {
		t.Run(name, func(t *testing.T) {
			onlyInvalid(t, editReport(lena, report, map[string]any{test.field: test.value}), test.field)
		})
	}
	onlyInvalid(t, editComment(lena, comment, map[string]any{"body": strings.Repeat("a", 16001)}), "body")
	onlyInvalid(t, editComment(lena, comment, map[string]any{"format": "html"}), "format")
	onlyInvalid(t, lena.PostJSON(reportPath(report)+"/edit", map[string]any{"title": "A", "description": nil, "format": "plain"}), "edited_at")
}

func TestALongTextMayStayAsLongAsItIs(t *testing.T) {
	t.Parallel()
	desk, report := newEdited(t)
	long := strings.Repeat("é", 20000)
	set(t, desk.Client, report, db.Values{"description": long})
	comment := desk.comment(desk.lena, models.Comment{ReportID: report.ID, Body: long})
	lena := desk.ActingAs(desk.lena)

	onlyInvalid(t, editReport(lena, report, map[string]any{"description": long + "a"}), "description")
	onlyInvalid(t, editComment(lena, comment, map[string]any{"body": long + "a"}), "body")
	editReport(lena, report, map[string]any{"description": long}).AssertOK()
	editComment(lena, comment, map[string]any{"body": long}).AssertOK()
}

func TestAnEditedCommentNeedsATextOrAFileBesideIt(t *testing.T) {
	t.Parallel()
	desk, report := newEdited(t)
	comment := desk.comment(desk.lena, models.Comment{ReportID: report.ID})
	lena := desk.ActingAs(desk.lena)
	image := models.Attachment{ReportID: report.ID, CommentID: &comment.ID, OriginalName: "a.png", MIME: new("image/png")}
	inText := image
	inText.InlineKey = new("kept12345")
	createFile(t, desk.Client, inText)

	for _, body := range []any{nil, "", " "} {
		refused := editComment(lena, comment, map[string]any{"body": body})
		onlyInvalid(t, refused, "body")
		refused.AssertInvalidMessage("body", "Write a reply or attach an image.")
	}
	lena.PostJSON(fmt.Sprintf("%s/%d/edit", commentsPath, comment.ID), map[string]any{"format": "plain", "edited_at": nil}).
		AssertJSONPath("errors.body", []any{"Write a reply or attach an image."})

	createFile(t, desk.Client, image)
	editComment(lena, comment, map[string]any{"body": nil}).AssertOK().AssertJSONPath("data.body", "")
}

func TestImagesThatWereTakenOutOfTheTextAreDeleted(t *testing.T) {
	t.Parallel()
	desk, report := newEdited(t)
	comment := desk.comment(desk.lena, models.Comment{ReportID: report.ID})
	add := func(comment *int64, key *string, name string) models.Attachment {
		return createFile(t, desk.Client, models.Attachment{ReportID: report.ID, CommentID: comment, InlineKey: key, OriginalName: name, MIME: new("image/png")})
	}
	kept := add(&comment.ID, new("kept12345"), "kept.png")
	gone := add(&comment.ID, new("gone12345"), "gone.png")
	beside := add(&comment.ID, nil, "beside.png")
	ofReport := add(nil, new("gone12345"), "report.png")
	besideReport := add(nil, nil, "beside-report.png")
	left := func() []int64 {
		ids, err := model.Query[models.Attachment]().OrderBy("id").Pluck[int64](desk.Context(), "id")
		if err != nil {
			t.Fatal(err)
		}

		return ids
	}

	editComment(desk.ActingAs(desk.lena), comment, map[string]any{"body": "Look: ![a.png](image:kept12345)"}).AssertOK().
		AssertJSONCount("data.attachments", 2).AssertJSONPath("data.attachments.0.key", "kept12345").AssertJSONPath("data.attachments.1.key", nil)

	if got, want := left(), []int64{kept.ID, beside.ID, ofReport.ID, besideReport.ID}; !slices.Equal(got, want) {
		t.Errorf("the files %v are left, want %v", got, want)
	}
	desk.Disk("local").AssertMissing(gone.Path).AssertExists(kept.Path).AssertExists(beside.Path).AssertExists(ofReport.Path)

	editReport(desk.ActingAs(desk.lena), report, nil).AssertOK()
	if got, want := left(), []int64{kept.ID, beside.ID, besideReport.ID}; !slices.Equal(got, want) {
		t.Errorf("the files %v are left, want %v", got, want)
	}
}

func TestATextTakesImagesForAWhileAfterAnEdit(t *testing.T) {
	t.Parallel()
	desk, report := newEdited(t)
	comment := desk.comment(desk.lena, models.Comment{ReportID: report.ID, CreatedAt: noon})
	desk.Travel(48 * time.Hour)
	lena := desk.ActingAs(desk.lena)
	uploads := map[string]func() *webtest.Response{
		"a report": func() *webtest.Response {
			return uploadWithKey(lena, filesPath(report), "late12345", screenshot("a.png"))
		},
		"a comment": func() *webtest.Response {
			return uploadWithKey(lena, commentFilesPath(comment), "late12345", screenshot("a.png"))
		},
	}
	for _, upload := range uploads {
		upload().AssertConflict().AssertJSONPath("code", "expired")
	}
	editReport(lena, report, map[string]any{"description": "![a.png](image:late12345)"}).AssertOK()
	editComment(lena, comment, map[string]any{"body": "![a.png](image:late12345)"}).AssertOK()

	desk.Travel(30 * time.Minute)
	for _, upload := range uploads {
		upload().AssertCreated().AssertJSONPath("data.key", "late12345")
	}
	desk.Travel(time.Second)
	for _, upload := range uploads {
		upload().AssertConflict().AssertJSONPath("code", "expired")
	}
}

func uploadWithKey(client *laraveltest.Client, path, key string, file webtest.File) *webtest.Response {
	return client.WithHeader("Accept", "application/json").Upload(path, url.Values{"key": {key}}, file)
}

func TestAKeyIsForImagesAlone(t *testing.T) {
	t.Parallel()
	desk, report := newEdited(t)
	lena := desk.ActingAs(desk.lena)

	uploadWithKey(lena, filesPath(report), "shot12345", screenshot("a.png")).AssertCreated().AssertJSONPath("data.key", "shot12345")
	uploadWithKey(lena, filesPath(report), "file12345", webtest.File{Field: "file", Name: "a.txt", Content: []byte("text")}).
		AssertCreated().AssertJSONPath("data.key", nil)
	for _, key := range []string{"short", "has space", "with-dash1", "UPPER12345", strings.Repeat("a", 33), "ключ123456"} {
		onlyInvalid(t, uploadWithKey(lena, filesPath(report), key, screenshot("a.png")), "key")
	}
	desk.AssertDatabaseCount("feedback_attachments", 2)
}

func TestNewTextsKeepTheirFormat(t *testing.T) {
	t.Parallel()
	desk, report := newEdited(t)
	lena := desk.ActingAs(desk.lena)

	for given, want := range map[string]string{"markdown": "markdown", "plain": "plain", "": "plain"} {
		sent := map[string]any{"description": "**Steps**"}
		reply := map[string]any{"body": "**Again**"}
		if given != "" {
			sent["format"], reply["format"] = given, given
		}
		var created struct{ Data struct{ ID int64 } }
		decode(t, lena.PostJSON(reportsPath, body(sent)).AssertCreated().Body, &created)
		lena.GetJSON(reportPath(models.Report{ID: created.Data.ID})).AssertJSONPath("data.format", want).AssertJSONPath("data.description", "**Steps**")

		lena.PostJSON(repliesPath(report), reply).AssertCreated()
		comments := commentsOf(t, desk.Client, report)
		if last := comments[len(comments)-1]; string(last.Format()) != want || last.Body != "**Again**" {
			t.Errorf("a reply with the format %q was stored as %+v", given, last)
		}
	}
	onlyInvalid(t, lena.PostJSON(reportsPath, body(map[string]any{"format": "html"})), "format")
	onlyInvalid(t, lena.PostJSON(repliesPath(report), map[string]any{"body": "A", "format": "html"}), "format")
}
