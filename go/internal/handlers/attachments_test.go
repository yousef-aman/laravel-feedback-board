package handlers_test

import (
	"fmt"
	"image"
	"image/jpeg"
	"path"
	"strings"
	"testing"
	"time"

	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/webtest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func filesPath(report models.Report) string {
	return fmt.Sprintf("%s/%d/attachments", reportsPath, report.ID)
}

func filePath(file models.Attachment) string {
	return fmt.Sprintf("%s/attachments/%d", boardPath, file.ID)
}

// upload sends a file as the form's script does, which asks for JSON.
func upload(client *laraveltest.Client, report models.Report, file webtest.File) *webtest.Response {
	return client.WithHeader("Accept", "application/json").Upload(filesPath(report), nil, file)
}

func screenshot(name string) webtest.File {
	return webtest.FakeImage("file", name, 4, 3)
}

func onlyFile(t *testing.T, client *laraveltest.Client) models.Attachment {
	t.Helper()
	all, err := model.Query[models.Attachment]().Get(client.Context())
	if err != nil || len(all) != 1 {
		t.Fatalf("found %d files, want 1: %v", len(all), err)
	}

	return all[0]
}

// createFile stores a file as it may have come in with other settings than today's.
func createFile(t *testing.T, client *laraveltest.Client, file models.Attachment) models.Attachment {
	t.Helper()
	file.Disk = "local"
	file.Path = fmt.Sprintf("feedback-board/%d/%s", file.ReportID, file.OriginalName)
	if err := client.Disk("local").Put(client.Context(), file.Path, []byte("abc")); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(client.Context(), &file); err != nil {
		t.Fatal(err)
	}

	return file
}

func TestAFileIsStoredWithItsReport(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	client.TravelTo(noon)
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	image := screenshot("Shot 1.PNG")

	res := upload(client.ActingAs(lena), report, image)

	file := onlyFile(t, client)
	res.AssertCreated().AssertHeader("Cache-Control", "no-store, private").AssertExactJSON(map[string]any{"data": map[string]any{
		"id": file.ID, "name": "Shot 1.PNG", "url": "http://example.com" + filePath(file), "image": true,
		"size": len(image.Content), "key": nil, "created_at": "2026-10-31T12:00:00+00:00",
	}})
	if folder := fmt.Sprintf("feedback-board/%d", report.ID); path.Dir(file.Path) != folder || path.Ext(file.Path) != ".png" || len(path.Base(file.Path)) != 44 {
		t.Errorf("the file is at %s, want a random name in %s", file.Path, folder)
	}
	if file.ReportID != report.ID || file.CommentID != nil || file.Disk != "local" || *file.MIME != "image/png" {
		t.Errorf("the file was stored as %+v", file)
	}
	client.Disk("local").AssertContents(file.Path, string(image.Content))
}

func TestWhoMayAddAFile(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	yara := testapp.CreateUser(t, client, testapp.User{Email: "yara@example.test"})
	omar := testapp.CreateUser(t, client, testapp.User{Email: "omar@example.test", IsDeveloper: true})
	report := testapp.CreateReport(t, client, lena, models.Report{})

	upload(client, report, screenshot("a.png")).AssertUnauthorized().AssertHeader("Content-Type", "application/json")
	upload(client.ActingAs(yara), report, screenshot("a.png")).AssertForbidden()
	upload(client.ActingAs(omar), report, screenshot("a.png")).AssertForbidden()
	upload(client.ActingAs(lena), models.Report{ID: report.ID + 1}, screenshot("a.png")).AssertNotFound()

	client.AssertDatabaseEmpty("feedback_attachments")
}

func TestTheWindowForFiles(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	client.FreezeSecond()
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})

	client.Travel(30 * time.Minute)
	upload(client.ActingAs(lena), report, screenshot("a.png")).AssertCreated()
	client.Travel(time.Second)
	upload(client.ActingAs(lena), report, screenshot("b.png")).AssertConflict().AssertExactJSON(map[string]any{
		"message": "The window for adding files to this report has closed.",
		"code":    "expired",
	})
	client.AssertDatabaseCount("feedback_attachments", 1)
}

func TestAReportTakesSoManyFiles(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, testapp.Configure(func(cfg *feedbackboard.Config) { cfg.Attachments.MaxFiles = 1 }))
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	comment := &models.Comment{ReportID: report.ID, AuthorRole: models.RoleReporter, Body: "One more thing"}
	if err := model.Create(client.Context(), comment); err != nil {
		t.Fatal(err)
	}
	reply := createFile(t, client, models.Attachment{ReportID: report.ID, CommentID: &comment.ID, OriginalName: "reply.png"})

	upload(client.ActingAs(lena), report, screenshot("a.png")).AssertCreated()
	upload(client.ActingAs(lena), report, screenshot("b.png")).
		AssertUnprocessable().AssertInvalidMessage("file", "You can attach up to 1 files.")

	client.AssertDatabaseCount("feedback_attachments", 2)
	if kept := testapp.StoredFiles(t, client); len(kept) != 2 {
		t.Errorf("the disk has %v, want %s and the first file", kept, reply.Path)
	}
}

func TestWhichFilesAreAccepted(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, testapp.Configure(func(cfg *feedbackboard.Config) {
		cfg.Attachments.MaxKB = 2
		cfg.Attachments.Extensions = []string{".PNG", "txt"}
	}))
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})

	for name, file := range map[string]webtest.File{
		"a program called .png":                       {Field: "file", Name: "a.png", Content: []byte("\x7fELF\x02\x01\x01\x00 and so on")},
		"a page called .txt":                          {Field: "file", Name: "a.txt", Content: []byte("<!doctype html><script>alert(1)</script>")},
		"an image of a type that this app leaves out": {Field: "file", Name: "a.png", Content: []byte("GIF89a\x01\x00\x01\x00\x00\x00\x00;")},
		"too large":                                   {Field: "file", Name: "a.txt", Content: []byte(strings.Repeat("a", 2*1024+1))},
		"empty":                                       {Field: "file", Name: "a.txt"},
		"another field":                               screenshotIn("image"),
	} {
		t.Run(name, func(t *testing.T) {
			upload(client.ActingAs(lena), report, file).AssertUnprocessable().AssertInvalid("file")
		})
	}
	client.ActingAs(lena).PostJSON(filesPath(report), map[string]any{"file": "a.png"}).AssertUnprocessable().AssertInvalid("file")
	client.AssertDatabaseEmpty("feedback_attachments")

	upload(client.ActingAs(lena), report, webtest.File{Field: "file", Name: "a.txt", Content: []byte(strings.Repeat("a", 2*1024))}).AssertCreated()
}

func screenshotIn(field string) webtest.File {
	return webtest.FakeImage(field, "a.png", 4, 3)
}

func TestTheLimitFollowsTheSettings(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, testapp.Configure(func(cfg *feedbackboard.Config) { cfg.Attachments.MaxKB = 20 * 1024 }))
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})

	// More than the framework takes in one request by itself.
	large := webtest.File{Field: "file", Name: "a.log", Content: []byte(strings.Repeat("line\n", 20*1024*1024/5))}
	upload(client.ActingAs(lena), report, large).AssertCreated()
	large.Content = append(large.Content, "a line more than allowed\n"...)
	upload(client.ActingAs(lena), report, large).AssertUnprocessable().AssertInvalid("file")
}

func TestUploadsAreLimitedPerUser(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	client.Freeze()
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})

	for range 60 {
		client.ActingAs(lena).PostJSON(filesPath(report), nil).AssertUnprocessable()
	}
	client.ActingAs(lena).PostJSON(filesPath(report), nil).AssertTooManyRequests()
}

func TestTheNameOfAFile(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})

	for given, want := range map[string]string{
		strings.Repeat("ص", 300) + ".png": strings.Repeat("ص", 251) + ".png",
		strings.Repeat("a", 251) + ".png": strings.Repeat("a", 251) + ".png",
		"\xE9cran.png":                    "?cran.png",
		"../../etc/a.png":                 "a.png",
		"a." + strings.Repeat("png", 100): "a." + strings.Repeat("png", 100)[:233] + ".pngpngpngpngpngpngp",
	} {
		report := testapp.CreateReport(t, client, lena, models.Report{})
		upload(client.ActingAs(lena), report, webtest.File{Field: "file", Name: given, Content: screenshot("a.png").Content}).AssertCreated()

		file, err := model.Query[models.Attachment]().WhereEq("feedback_item_id", report.ID).First(client.Context())
		if err != nil {
			t.Fatal(err)
		}
		if file.OriginalName != want {
			t.Errorf("%q was stored as %q, want %q", given, file.OriginalName, want)
		}
	}
}

func TestPhotosAreStoredWithoutTheirLocation(t *testing.T) {
	t.Parallel()
	const location = "\xFF\xE1\x00\x0BExif\x00\x00GPS"
	var picture strings.Builder
	if err := jpeg.Encode(&picture, image.NewGray(image.Rect(0, 0, 8, 8)), nil); err != nil {
		t.Fatal(err)
	}
	photo := "\xFF\xD8" + location + picture.String()[2:]

	for name, test := range map[string]struct {
		strip         bool
		given, stored string
	}{
		"a photo":                              {true, photo, picture.String()},
		"a photo, in an app that keeps it all": {false, photo, photo},
		"a file of another type":               {true, "%PDF-1.7 " + location, "%PDF-1.7 " + location},
	} {
		t.Run(name, func(t *testing.T) {
			client := testapp.New(t, testapp.Configure(func(cfg *feedbackboard.Config) {
				cfg.Attachments.StripMetadata = test.strip
			}))
			lena := testapp.CreateUser(t, client, testapp.User{})
			report := testapp.CreateReport(t, client, lena, models.Report{})

			upload(client.ActingAs(lena), report, webtest.File{Field: "file", Name: "a.jpg", Content: []byte(test.given)}).
				AssertCreated().AssertJSONPath("data.size", len(test.stored))
			client.Disk("local").AssertContents(onlyFile(t, client).Path, test.stored)
		})
	}
}

func TestWhoMayOpenAFile(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	yara := testapp.CreateUser(t, client, testapp.User{Email: "yara@example.test"})
	omar := testapp.CreateUser(t, client, testapp.User{Email: "omar@example.test", IsDeveloper: true})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	inComment := func(internal bool) models.Attachment {
		comment := &models.Comment{ReportID: report.ID, AuthorRole: models.RoleDeveloper, Body: "Look", IsInternal: internal}
		if err := model.Create(client.Context(), comment); err != nil {
			t.Fatal(err)
		}

		return createFile(t, client, models.Attachment{ReportID: report.ID, CommentID: &comment.ID, OriginalName: "a.png", MIME: new("image/png")})
	}
	own := createFile(t, client, models.Attachment{ReportID: report.ID, OriginalName: "a.png", MIME: new("image/png")})
	reply, note := inComment(false), inComment(true)

	client.WithoutRedirects().Get(filePath(own)).AssertRedirectToRoute("login")
	for _, file := range []models.Attachment{own, reply, note} {
		client.ActingAs(yara).Get(filePath(file)).AssertForbidden()
		client.ActingAs(omar).Get(filePath(file)).AssertOK()
	}
	client.ActingAs(lena).Get(filePath(own)).AssertOK()
	client.ActingAs(lena).Get(filePath(reply)).AssertOK()
	client.ActingAs(lena).Get(filePath(note)).AssertForbidden()

	if err := client.Disk("local").Delete(client.Context(), own.Path); err != nil {
		t.Fatal(err)
	}
	client.ActingAs(lena).Get(filePath(own)).AssertNotFound()
	client.ActingAs(lena).Get(filePath(models.Attachment{ID: note.ID + 1})).AssertNotFound()

	if err := model.Update(client.Context(), &reply, db.Values{"disk": "old"}); err != nil {
		t.Fatal(err)
	}
	client.ActingAs(lena).Get(filePath(reply)).AssertNotFound()
	client.AssertReported(files.ErrNoDisk)
}

func TestOnlyImagesOpenInThePage(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	open := func(name string, mime *string) *webtest.Response {
		file := createFile(t, client, models.Attachment{ReportID: report.ID, OriginalName: name, MIME: mime})

		return client.ActingAs(lena).Get(filePath(file)).AssertOK().AssertHeader("X-Content-Type-Options", "nosniff")
	}

	open("Shot 1.PNG", new("image/png")).
		AssertHeader("Content-Type", "image/png").
		AssertHeader("Content-Disposition", `inline; filename="Shot 1.PNG"`).
		AssertHeader("Content-Security-Policy", "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox").
		AssertHeader("Cache-Control", "private, max-age=3600")
	open("صورة.webp", new("image/webp")).AssertHeaderContains("Content-Disposition", "inline; filename*=utf-8''%D8%B5")

	for name, mime := range map[string]*string{
		"logo.svg":  new("image/svg+xml"),
		"spec.pdf":  new("application/pdf"),
		"photo.png": new("image/jpeg"),
		"page.png":  new("text/html"),
		"old.png":   nil,
	} {
		open(name, mime).AssertDownload(name).
			AssertHeaderContains("Content-Security-Policy", "sandbox").
			AssertHeader("Cache-Control", "private, no-cache")
	}
}
