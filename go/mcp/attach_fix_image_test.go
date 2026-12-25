package mcp_test

import (
	"crypto/sha256"
	"fmt"
	"net/http"
	"net/http/httptest"
	"regexp"
	"strings"
	"testing"
	"time"

	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/webtest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

var uploadCommand = regexp.MustCompile(`^curl -sS -F image=@FILE "(http://example\.com/feedback-board/mcp/fix-image/(\d+)\?token=([A-Za-z0-9]{40}))"$`)

// newPainter is an agent with a draft on a report, for which it wants to upload an image.
func newPainter(t testing.TB, change ...func(cfg *feedbackboard.Config)) (agent, models.Report) {
	t.Helper()

	return newPainterIn(t, withAgents("drafts", change...))
}

func newPainterIn(t testing.TB, with ...laraveltest.Option) (agent, models.Report) {
	t.Helper()
	a := newAgent(t, models.LevelDrafts, with...)
	report := a.report(models.Report{})
	a.prepared(models.PreparedReply{ReportID: report.ID})

	return a, report
}

// uploadLink gives the address of the command that the tool returns.
func (a agent) uploadLink(report models.Report) string {
	a.t.Helper()
	text := a.says("attach_fix_image", args{"id": report.ID})
	command, ok := strings.CutPrefix(text, "The developer sees the image on the board before anything is sent. The link works once and expires in 10 minutes.\n\n")
	parts := uploadCommand.FindStringSubmatch(command)
	if !ok || parts == nil {
		a.t.Fatalf("the answer is %q", text)
	}

	return parts[1]
}

func (a agent) upload(address string, files ...webtest.File) *webtest.Response {
	return a.WithHeader("Accept", "application/json").Upload(address, nil, files...)
}

func after(name string) webtest.File { return webtest.FakeImage("image", name, 2, 2) }

func assertNotFoundAndEmpty(t testing.TB, res *webtest.Response) {
	t.Helper()
	res.AssertNotFound()
	if len(res.Body) != 0 {
		t.Errorf("the answer is %s, want an empty one", res.Body)
	}
}

func TestALinkForAnAfterImage(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelDrafts, withAgents("drafts"))
	report := a.report(models.Report{})
	a.approved(report, a.omar, models.ViaBoard)

	link := a.uploadLink(report)

	reply := a.reply(report)
	if !strings.HasPrefix(link, fmt.Sprintf("http://example.com/feedback-board/mcp/fix-image/%d?", reply.ID)) {
		t.Errorf("the link %s is not for reply %d", link, reply.ID)
	}
	if reply.State != models.ReplyDraft || reply.ApprovedBy != (models.UserRef{}) || reply.ApprovedAt != nil {
		t.Errorf("the reply was stored as %+v, want a draft", reply)
	}
	_, token, _ := strings.Cut(link, "token=")
	if want := fmt.Sprintf("%x", sha256.Sum256([]byte(token))); *reply.UploadTokenHash != want {
		t.Errorf("the token was stored as %s, want %s", *reply.UploadTokenHash, want)
	}
	if want := noon.Add(10 * time.Minute); !reply.UploadExpiresAt.Equal(want) {
		t.Errorf("the link ends at %s, want %s", reply.UploadExpiresAt, want)
	}
}

func TestNoLinkWithoutAPreparedReply(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelDrafts, withAgents("drafts"))
	report := a.report(models.Report{})
	a.prepared(models.PreparedReply{ReportID: report.ID, State: models.ReplyDiscarded})

	a.assertRefused(fmt.Sprintf("Report %d has no prepared reply. Call finish_report first with live: false.", report.ID), "attach_fix_image", args{"id": report.ID})
	a.assertRefused("Report 999999 was not found.", "attach_fix_image", args{"id": 999999})
}

func TestNoLinkInAnAppWithoutImages(t *testing.T) {
	t.Parallel()
	a, report := newPainter(t, func(cfg *feedbackboard.Config) { cfg.Attachments.Extensions = []string{"pdf", "txt"} })

	a.assertRefused("This app does not accept images.", "attach_fix_image", args{"id": report.ID})
}

func TestTheLinkBehindAProxyThatEndsTLS(t *testing.T) {
	t.Parallel()
	a, report := newPainter(t)
	body := inJSON(t, args{"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": args{"name": "attach_fix_image", "arguments": args{"id": report.ID}}})
	request := httptest.NewRequest("POST", strings.Replace(testapp.URL, "https:", "http:", 1)+path, strings.NewReader(body))

	res := a.connection.Do(request).AssertOK()

	if want := fmt.Sprintf(`-F image=@FILE \"%s/feedback-board/mcp/fix-image/%d?token=`, testapp.URL, a.reply(report).ID); !strings.Contains(string(res.Body), want) {
		t.Errorf("the answer is %s, want %s in it", res.Body, want)
	}
}

func TestTheAfterImageGoesToTheReply(t *testing.T) {
	t.Parallel()
	a, report := newPainter(t)
	link := a.uploadLink(report)
	disk := a.Disk("local")

	a.upload(link, after("shot.png")).AssertOK().AssertExactJSON(map[string]any{"stored": true})

	first := a.reply(report)
	if *first.ImageDisk != "local" || !strings.HasPrefix(*first.ImagePath, fmt.Sprintf("feedback-board/%d/", report.ID)) ||
		*first.ImageName != "after.png" || *first.ImageMIME != "image/png" || *first.ImageSize != int64(len(after("shot.png").Content)) {
		t.Errorf("the image was stored as %+v", first)
	}
	if first.State != models.ReplyDraft || first.UploadTokenHash != nil || first.UploadExpiresAt != nil {
		t.Errorf("the reply was stored as %+v, want a draft without a link", first)
	}
	disk.AssertExists(*first.ImagePath)
	a.AssertDatabaseCount("feedback_attachments", 0)

	assertNotFoundAndEmpty(t, a.upload(link, after("again.png")))

	// Its content is a PNG, whatever the agent calls it.
	page := after("page.png")
	page.Name = "page.html"
	a.upload(a.uploadLink(report), page).AssertOK()

	second := a.reply(report)
	if *second.ImageName != "after.png" || *second.ImageMIME != "image/png" || *second.ImagePath == *first.ImagePath {
		t.Errorf("the second image was stored as %+v", second)
	}
	disk.AssertExists(*second.ImagePath)
	disk.AssertMissing(*first.ImagePath)
}

func TestANewLinkReplacesTheOneBefore(t *testing.T) {
	t.Parallel()
	a, report := newPainter(t)
	first, second := a.uploadLink(report), a.uploadLink(report)

	assertNotFoundAndEmpty(t, a.upload(first, after("a.png")))
	a.upload(second, after("a.png")).AssertOK()
}

func TestOnlyTheLinkMayUpload(t *testing.T) {
	t.Parallel()
	a, report := newPainter(t)
	link := a.uploadLink(report)
	address, token, _ := strings.Cut(link, "?token=")
	folder := strings.TrimSuffix(address, fmt.Sprint(a.reply(report).ID))

	for _, wrong := range []string{
		address,
		address + "?token=",
		address + "?token[]=" + token,
		address + "?token=" + strings.Repeat("a", 40),
		folder + "999999?token=" + token,
		folder + "abc?token=" + token,
	} {
		assertNotFoundAndEmpty(t, a.upload(wrong, after("a.png")))
	}
	if reply := a.reply(report); reply.ImagePath != nil || reply.UploadTokenHash == nil {
		t.Errorf("the reply was stored as %+v", reply)
	}
	a.upload(link, after("a.png")).AssertOK()
}

func TestALinkEndsWithItsDraft(t *testing.T) {
	t.Parallel()

	for name, change := range map[string]func(a agent, reply models.PreparedReply){
		"after ten minutes": func(a agent, _ models.PreparedReply) { a.Travel(10 * time.Minute) },
		"when it was approved": func(a agent, reply models.PreparedReply) {
			update(a.t, a.Client, &reply, db.Values{"state": models.ReplyApproved})
		},
		"when it was sent": func(a agent, reply models.PreparedReply) {
			update(a.t, a.Client, &reply, db.Values{"state": models.ReplySent})
		},
		"when it was discarded": func(a agent, reply models.PreparedReply) {
			update(a.t, a.Client, &reply, db.Values{"state": models.ReplyDiscarded})
		},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			a, report := newPainter(t)
			link := a.uploadLink(report)
			change(a, a.reply(report))

			assertNotFoundAndEmpty(t, a.upload(link, after("a.png")))

			if reply := a.reply(report); reply.ImagePath != nil {
				t.Errorf("the reply was stored as %+v, want no image", reply)
			}
		})
	}
}

func TestAReplyThatWasApprovedWhileTheDiskWroteTakesNoImage(t *testing.T) {
	t.Parallel()
	var files []string
	approve := func() {}
	disk := testapp.RemoteDisk(t, func(_ http.ResponseWriter, r *http.Request) {
		files = append(files, r.Method+" "+r.URL.Path)
		if r.Method == http.MethodPut {
			approve()
		}
	})
	a, report := newPainterIn(t, disk, withAgents("drafts", func(cfg *feedbackboard.Config) { cfg.Attachments.Disk = "remote" }))
	link := a.uploadLink(report)
	approve = func() {
		// The lock of the reply lasts ten seconds.
		a.Travel(11 * time.Second)
		shown := a.reply(report)
		err := reports.PreparedReplies{Enabled: true}.Approve(a.Context(), shown, shown.Fingerprint(), a.omar.Ref(), models.ViaBoard)
		if err != nil {
			t.Error(err)
		}
	}

	assertNotFoundAndEmpty(t, a.upload(link, after("a.png")))

	if reply := a.reply(report); reply.State != models.ReplyApproved || reply.ImagePath != nil {
		t.Errorf("the reply was stored as %+v", reply)
	}
	if len(files) != 2 || files[1] != strings.Replace(files[0], "PUT", "DELETE", 1) {
		t.Errorf("the disk was asked for %v", files)
	}
}

func TestARefusedImageLeavesTheLink(t *testing.T) {
	t.Parallel()
	a, report := newPainter(t, func(cfg *feedbackboard.Config) { cfg.Attachments.MaxKB = 10 })
	link := a.uploadLink(report)
	big, document, elsewhere := after("big.png"), after("a.png"), after("a.png")
	big.Content = append(big.Content, make([]byte, 11<<10)...)
	document.Name, document.Content = "notes.txt", []byte("Notes")
	elsewhere.Field = "picture"

	for want, files := range map[string][]webtest.File{
		"The image field must not be greater than 10 kilobytes.":             {big},
		"The image field must be a file of type: jpg, jpeg, png, gif, webp.": {document},
		"The image field is required.":                                       {elsewhere},
		"The image field must be a file.":                                    {after("a.png"), after("b.png")},
	} {
		a.upload(link, files...).AssertUnprocessable().AssertExactJSON(map[string]any{"errors": []string{want}})
	}
	a.Upload(link, nil).AssertUnprocessable().AssertExactJSON(map[string]any{"errors": []string{"The image field is required."}})

	if reply := a.reply(report); reply.ImagePath != nil || reply.UploadTokenHash == nil {
		t.Errorf("the reply was stored as %+v", reply)
	}
	if stored := testapp.StoredFiles(t, a.Client); len(stored) != 0 {
		t.Errorf("the disk has %v", stored)
	}
	a.upload(link, after("a.png")).AssertOK()
}

func TestAnOldImageThatStaysIsOnlyReported(t *testing.T) {
	t.Parallel()
	a, report := newPainter(t)
	reply := a.reply(report)
	update(t, a.Client, &reply, db.Values{
		"image_disk": "gone", "image_path": "old.png", "image_name": "after.png", "image_mime": "image/png", "image_size": 9,
	})

	a.upload(a.uploadLink(report), after("a.png")).AssertOK()

	if reply := a.reply(report); *reply.ImageDisk != "local" || *reply.ImagePath == "old.png" {
		t.Errorf("the image was stored as %+v", reply)
	}
	a.AssertReported(files.ErrNoDisk)
}

func TestTheLimitOfUploads(t *testing.T) {
	t.Parallel()
	a, report := newPainter(t)
	link := a.uploadLink(report)

	for range 10 {
		assertNotFoundAndEmpty(t, a.upload(link+"x", after("a.png")))
	}

	a.upload(link, after("a.png")).AssertTooManyRequests()
}

func TestAnAppWithoutRepliesTakesNoImage(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelSend, withAgents("off"))
	reply := a.prepared(models.PreparedReply{
		ReportID: a.report(models.Report{}).ID, UploadTokenHash: new(fmt.Sprintf("%x", sha256.Sum256([]byte("token")))), UploadExpiresAt: new(noon.Add(time.Minute)),
	})

	a.upload(fmt.Sprintf("%s/fix-image/%d?token=token", path, reply.ID), after("a.png")).AssertNotFound()
}
