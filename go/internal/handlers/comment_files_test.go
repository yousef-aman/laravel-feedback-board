package handlers_test

import (
	"fmt"
	"strings"
	"testing"
	"time"

	"go.laravel.com/laraveltest"
	"go.laravel.com/webtest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func commentFilesPath(comment models.Comment) string {
	return fmt.Sprintf("%s/api/v1/comments/%d/attachments", boardPath, comment.ID)
}

func uploadForComment(client *laraveltest.Client, comment models.Comment, file webtest.File) *webtest.Response {
	return client.WithHeader("Accept", "application/json").Upload(commentFilesPath(comment), nil, file)
}

func TestAnImageIsAddedToAComment(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	client.TravelTo(time.Date(2026, 10, 31, 12, 0, 0, 0, time.UTC))
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	comment := testapp.CreateComment(t, client, lena, models.Comment{ReportID: report.ID})
	image := screenshot("after.png")

	res := uploadForComment(client.ActingAs(lena), comment, image)

	file := onlyFile(t, client)
	res.AssertCreated().AssertHeader("Cache-Control", "no-store, private").AssertExactJSON(map[string]any{"data": map[string]any{
		"id": file.ID, "name": "after.png", "url": "http://example.com" + filePath(file), "image": true,
		"size": len(image.Content), "created_at": "2026-10-31T12:00:00+00:00",
	}})
	if file.ReportID != report.ID || file.CommentID == nil || *file.CommentID != comment.ID {
		t.Errorf("the file was stored as %+v, want it in comment %d of report %d", file, comment.ID, report.ID)
	}
	client.Disk("local").AssertContents(file.Path, string(image.Content))
}

func TestWhoMayAddAnImageToAComment(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	yara := testapp.CreateUser(t, client, testapp.User{Email: "yara@example.test"})
	omar := testapp.CreateUser(t, client, testapp.User{Email: "omar@example.test", IsDeveloper: true})
	dana := testapp.CreateUser(t, client, testapp.User{Email: "dana@example.test", IsDeveloper: true})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	comment := func(author *testapp.User, comment models.Comment) models.Comment {
		comment.ReportID = report.ID

		return testapp.CreateComment(t, client, author, comment)
	}
	ofLena := comment(lena, models.Comment{})
	ofOmar := comment(omar, models.Comment{})
	note := comment(omar, models.Comment{IsInternal: true})
	ofNobody := comment(nil, models.Comment{AuthorRole: models.RoleAI})

	uploadForComment(client, ofLena, screenshot("a.png")).AssertUnauthorized().AssertHeader("Content-Type", "application/json")
	for name, test := range map[string]struct {
		sender  *testapp.User
		comment models.Comment
	}{
		"a developer, for a comment of the reporter": {omar, ofLena},
		"the reporter, for a comment of a developer": {lena, ofOmar},
		"another developer":                          {dana, ofOmar},
		"another reporter":                           {yara, ofLena},
		"the reporter, for a comment of nobody":      {lena, ofNobody},
		"a developer, for a comment of nobody":       {omar, ofNobody},
	} {
		t.Run(name, func(t *testing.T) {
			uploadForComment(client.ActingAs(test.sender), test.comment, screenshot("a.png")).AssertForbidden()
		})
	}
	uploadForComment(client.ActingAs(lena), models.Comment{ID: ofNobody.ID + 1}, screenshot("a.png")).AssertNotFound()
	client.AssertDatabaseEmpty("feedback_attachments")

	uploadForComment(client.ActingAs(omar), ofOmar, screenshot("a.png")).AssertCreated()
	uploadForComment(client.ActingAs(omar), note, screenshot("a.png")).AssertCreated()
	omar.IsDeveloper = false
	uploadForComment(client.ActingAs(omar), ofOmar, screenshot("a.png")).AssertForbidden()
	client.AssertDatabaseCount("feedback_attachments", 2)
}

func TestTheWindowForImagesOfAComment(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	client.FreezeSecond()
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	client.Travel(time.Hour)
	comment := testapp.CreateComment(t, client, lena, models.Comment{ReportID: report.ID})

	client.Travel(30 * time.Minute)
	uploadForComment(client.ActingAs(lena), comment, screenshot("a.png")).AssertCreated()
	client.Travel(time.Second)
	uploadForComment(client.ActingAs(lena), comment, screenshot("b.png")).AssertConflict().AssertExactJSON(map[string]any{
		"message": "Some images could not be saved.",
		"code":    "expired",
	})
	client.AssertDatabaseCount("feedback_attachments", 1)
}

func TestACommentTakesSoManyImages(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, testapp.Configure(func(cfg *feedbackboard.Config) { cfg.Attachments.MaxFiles = 2 }))
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	first := testapp.CreateComment(t, client, lena, models.Comment{ReportID: report.ID})
	second := testapp.CreateComment(t, client, lena, models.Comment{ReportID: report.ID})
	for _, name := range []string{"a.png", "b.png"} {
		createFile(t, client, models.Attachment{ReportID: report.ID, OriginalName: name})
	}

	uploadForComment(client.ActingAs(lena), first, screenshot("a.png")).AssertCreated()
	uploadForComment(client.ActingAs(lena), first, screenshot("b.png")).AssertCreated()
	uploadForComment(client.ActingAs(lena), first, screenshot("c.png")).
		AssertUnprocessable().AssertInvalidMessage("file", "You can attach up to 2 files.")
	uploadForComment(client.ActingAs(lena), second, screenshot("a.png")).AssertCreated()

	client.AssertDatabaseCount("feedback_attachments", 5)
	if kept := testapp.StoredFiles(t, client); len(kept) != 5 {
		t.Errorf("the disk has %v, want five files", kept)
	}
}

func TestACommentTakesImagesOnly(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, testapp.Configure(func(cfg *feedbackboard.Config) { cfg.Attachments.MaxKB = 2 }))
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	comment := testapp.CreateComment(t, client, lena, models.Comment{ReportID: report.ID})
	large := screenshot("a.png")
	large.Content = append(large.Content, strings.Repeat("a", 2*1024)...)

	for name, file := range map[string]webtest.File{
		"a PDF":                 {Field: "file", Name: "a.pdf", Content: []byte("%PDF-1.7 and so on")},
		"a program called .png": {Field: "file", Name: "a.png", Content: []byte("\x7fELF\x02\x01\x01\x00 and so on")},
		"too large":             large,
		"another field":         screenshotIn("image"),
	} {
		t.Run(name, func(t *testing.T) {
			uploadForComment(client.ActingAs(lena), comment, file).AssertUnprocessable().AssertInvalid("file")
		})
	}
	client.ActingAs(lena).PostJSON(commentFilesPath(comment), map[string]any{"file": "a.png"}).AssertUnprocessable().AssertInvalid("file")
	client.AssertDatabaseEmpty("feedback_attachments")
}

func TestReportsAndCommentsShareTheLimitOfUploads(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	client.Freeze()
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	comment := testapp.CreateComment(t, client, lena, models.Comment{ReportID: report.ID})

	for range 30 {
		client.ActingAs(lena).PostJSON(commentFilesPath(comment), nil).AssertUnprocessable()
		client.ActingAs(lena).PostJSON(filesPath(report), nil).AssertUnprocessable()
	}
	client.ActingAs(lena).PostJSON(commentFilesPath(comment), nil).AssertTooManyRequests()
}
