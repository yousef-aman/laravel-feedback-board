package mcp_test

import (
	"bytes"
	"fmt"
	"mime/multipart"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"testing"
	"testing/synctest"
	"time"

	"go.laravel.com/cache"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/agents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/handlers"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/mcp"
)

// The framework's requests share timers, which a synctest bubble may not leave to other tests. So the tests here call
// the handlers themselves.

func (a agent) hold(report models.Report) {
	a.t.Helper()
	held, err := cache.Lock(fmt.Sprintf("feedback-board:prepared:%d", report.ID), time.Hour).Acquire(a.Context())
	if !held || err != nil {
		a.t.Fatal("the lock is not free", err)
	}
}

func TestAToolWaitsForTheReplyThatSomebodyChanges(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		a := newSender(t)
		report := a.report(models.Report{})
		a.approved(report, a.omar, models.ViaTerminal)
		a.hold(report)
		server := mcp.Server(agents.Settings{Replies: reports.PreparedReplies{Enabled: true}, Timeout: time.Minute, ReplyMaxChars: 100, AcceptsImages: true})
		ctx := agents.With(a.Context(), agents.Agent{Key: *a.key, Level: models.LevelSend})

		for tool, arguments := range map[string]args{
			"finish_report":    {"reply": "Done.", "replace": true},
			"release_reply":    {},
			"attach_fix_image": {},
		} {
			arguments["id"] = report.ID
			call := inJSON(t, args{"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": a.params(tool, arguments)})
			answer := httptest.NewRecorder()

			server.ServeHTTP(answer, httptest.NewRequestWithContext(ctx, http.MethodPost, path, strings.NewReader(call)))

			if want := fmt.Sprintf("Report %d is busy; try again in a moment.", report.ID); !strings.Contains(answer.Body.String(), want) {
				t.Errorf("%s gave %s, want %q in it", tool, answer.Body, want)
			}
		}
		if reply := a.reply(report); reply.State != models.ReplyApproved {
			t.Errorf("the reply is now %+v", reply)
		}
	})
}

func TestAnUploadWaitsForTheReplyThatSomebodyChanges(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		a, report := newPainter(t)
		replies := reports.PreparedReplies{Enabled: true}
		token, err := replies.ExpectImage(a.Context(), a.reply(report))
		if err != nil {
			t.Fatal(err)
		}
		a.hold(report)
		var body bytes.Buffer
		form := multipart.NewWriter(&body)
		if part, err := form.CreateFormFile("image", "after.png"); err != nil {
			t.Fatal(err)
		} else if _, err := part.Write(after("after.png").Content); err != nil {
			t.Fatal(err)
		}
		form.Close()
		request := httptest.NewRequest(http.MethodPost, "/?token="+token, &body)
		request.Header.Set("Content-Type", form.FormDataContentType())
		request.SetPathValue("reply", strconv.FormatInt(a.reply(report).ID, 10))
		images := handlers.AfterImages{Replies: replies, Files: files.Storage{Disk: "local", Policy: files.Policy{MaxKB: 10, Extensions: []string{"png"}}}}

		res := images.Store(web.NewRequest(request).WithContext(a.Context()))

		if res.Status != http.StatusServiceUnavailable || len(res.Body) != 0 {
			t.Errorf("the answer is %d %s, want an empty 503", res.Status, res.Body)
		}
		if reply := a.reply(report); reply.ImagePath != nil || reply.UploadTokenHash == nil {
			t.Errorf("the reply was stored as %+v", reply)
		}
	})
}
