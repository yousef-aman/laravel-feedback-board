package handlers_test

import (
	"context"
	"net/http"
	"net/url"
	"strings"
	"sync"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/webtest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

type forgetKey struct{}

// forgetful runs the function that a request from [desk.forgotten] brings, as soon as the app has read the report.
var forgetful = laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
	options.QueryListener = func(ctx context.Context, query db.ExecutedQuery) {
		forget, _ := ctx.Value(forgetKey{}).(func())
		if forget != nil && strings.HasPrefix(query.SQL, "select") && strings.Contains(query.SQL, "feedback_items") {
			forget()
		}
	}
})

// forgotten is Lena, whose account is deleted after she was allowed to send something.
func (d desk) forgotten() *laraveltest.Client {
	return d.ActingAs(d.lena).WithContext(func(ctx context.Context) context.Context {
		return context.WithValue(ctx, forgetKey{}, sync.OnceFunc(func() {
			if _, err := feedbackboard.ForgetReporter(d.Context(), d.lena.AuthIdentifier()); err != nil {
				d.t.Error(err)
			}
		}))
	})
}

func TestNothingIsSavedOfAReporterWhoIsForgottenWhileTheySend(t *testing.T) {
	t.Parallel()
	photo := webtest.FakeImage("file", "lena.png", 2, 2)
	body := url.Values{"body": {"It is me, Lena"}}

	for name, send := range map[string]func(lena *laraveltest.Client, report models.Report, comment models.Comment) *webtest.Response{
		"a file": func(lena *laraveltest.Client, report models.Report, _ models.Comment) *webtest.Response {
			return upload(lena, report, photo)
		},
		"a reply with an image": func(lena *laraveltest.Client, report models.Report, _ models.Comment) *webtest.Response {
			return replyWithFile(lena, report, body, photo)
		},
		"the next image of a reply": func(lena *laraveltest.Client, _ models.Report, comment models.Comment) *webtest.Response {
			return uploadForComment(lena, comment, photo)
		},
		"an answer": func(lena *laraveltest.Client, report models.Report, _ models.Comment) *webtest.Response {
			return answer(lena, report, map[string]any{"fixed": true, "asked_at": report.ResolvedAt})
		},
		"an answer with a note": func(lena *laraveltest.Client, report models.Report, _ models.Comment) *webtest.Response {
			return answer(lena, report, map[string]any{"fixed": false, "asked_at": report.ResolvedAt, "note": "It is me, Lena"})
		},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			desk := newDesk(t, forgetful)
			desk.TravelTo(noon)
			report := desk.report(models.Report{Status: models.StatusResolved, ResolvedAt: new(noon)})
			comment := desk.comment(desk.lena, models.Comment{ReportID: report.ID, Body: "Before"})

			refused := send(desk.forgotten(), report, comment)

			notTheirs := desk.ActingAs(desk.lena).PostJSON(repliesPath(report), map[string]any{"body": "Again"}).AssertForbidden()
			if refused.AssertStatus(http.StatusForbidden).Body != notTheirs.Body {
				t.Errorf("the answer is %s, want %s", refused.Body, notTheirs.Body)
			}
			if stored := desk.Find[models.Report](report.ID); stored.ReporterAnswer != nil || stored.Status != models.StatusResolved || stored.Reporter != (models.UserRef{}) {
				t.Errorf("the report was stored as %+v", stored)
			}
			desk.AssertDatabaseCount("feedback_comments", 1).AssertDatabaseEmpty("feedback_activities").AssertDatabaseEmpty("feedback_attachments")
			if files := testapp.StoredFiles(t, desk.Client); len(files) != 0 {
				t.Errorf("the disk has %v", files)
			}
		})
	}
}
