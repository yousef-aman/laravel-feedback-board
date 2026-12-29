package handlers_test

import (
	"context"
	"net/http"
	"net/url"
	"testing"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/routing"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
	"go.laravel.com/webtest"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/handlers"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func TestAChangeHasTheTimeOfItsRoute(t *testing.T) {
	t.Parallel()
	var left time.Duration
	desk := newDesk(t, testapp.TimeLeft(&left))
	report := desk.report(models.Report{})
	photo := webtest.FakeImage("file", "photo.png", 2, 2)

	for name, act := range map[string]struct {
		send func()
		want time.Duration
	}{
		"a report": {
			send: func() {
				desk.ActingAs(desk.lena).PostJSON(reportsPath, map[string]any{"type": "bug", "title": "Save fails"}).AssertCreated()
			},
			want: 30 * time.Second,
		},
		"a file": {
			send: func() { upload(desk.ActingAs(desk.lena), report, photo).AssertCreated() },
			want: 5 * time.Minute,
		},
		"a comment": {
			send: func() {
				desk.commentWithFile(report, url.Values{"body": {"Hm"}, "internal": {"1"}}, photo).AssertCreated()
			},
			want: 5 * time.Minute,
		},
		"a move": {
			send: func() { desk.change(report, "/priority", map[string]any{"priority": "high"}).AssertOK() },
			want: 30 * time.Second,
		},
	} {
		act.send()
		if left > act.want || left < act.want-10*time.Second {
			t.Errorf("%s had %s left, want nearly %s", name, left, act.want)
		}
	}
}

func TestAChangeEndsWithItsRoute(t *testing.T) {
	t.Parallel()
	const timeout = 500 * time.Millisecond
	hung := testapp.RemoteDisk(t, func(_ http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodPut {
			return
		}
		select {
		case <-r.Context().Done():
		case <-t.Context().Done():
		}
	})

	for name, act := range map[string]struct {
		change func(r *web.Request, report models.Report) error
		locked bool
	}{
		"a row that stays locked": {
			change: func(r *web.Request, report models.Report) error {
				return reports.SetPriority(r, report.ID, new(models.PriorityHigh), models.UserRef{})
			},
			locked: true,
		},
		"a disk that hangs": {
			change: func(r *web.Request, report models.Report) error {
				var form struct {
					File *web.Upload `json:"file"`
				}
				if err := r.ValidateInto(&form, rule.Field(&form.File, rule.Required)); err != nil {
					return err
				}
				_, err := files.Storage{Policy: files.Policy{MaxFiles: 5}, Disk: "remote"}.AddToReport(r, form.File, "", report)

				return err
			},
		},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			var report models.Report
			ended := make(chan error, 1)
			desk := deskOf(t, testapp.NewIsolated(t, hung, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
				board := options.Routes.Web
				options.Routes.Web = func(route *routing.Router, cfg *config.Config) {
					board(route, cfg)
					route.Timeout(timeout).Middleware(handlers.ToTheEnd(timeout)).Post("/change", func(r *web.Request) *web.Response {
						err := act.change(r, report)
						ended <- err

						return web.Fail(err)
					})
				}
			})))
			report = desk.report(models.Report{})

			err := db.Transaction(desk.Context(), func(ctx context.Context) error {
				if act.locked {
					if err := model.Update(ctx, new(report), db.Values{"title": "Locked"}); err != nil {
						return err
					}
				}
				desk.Upload("/change", nil, webtest.FakeImage("file", "photo.png", 2, 2)).AssertStatus(http.StatusServiceUnavailable)
				select {
				case err := <-ended:
					if err == nil {
						t.Error("the change was made")
					}
				case <-time.After(10 * time.Second):
					t.Error("the change still waits")
				}

				return nil
			})
			if err != nil {
				t.Fatal(err)
			}

			desk.AssertDatabaseEmpty("feedback_attachments")
			if stored := desk.Find[models.Report](report.ID); stored.Priority != nil {
				t.Errorf("the report has the priority %s", *stored.Priority)
			}
		})
	}
}
