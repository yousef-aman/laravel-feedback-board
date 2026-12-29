package files_test

import (
	"context"
	"errors"
	"io"
	"net/http"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/routing"
	"go.laravel.com/schema"
	"go.laravel.com/web"
	"go.laravel.com/webtest"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

const (
	toReport  = "/report"
	toComment = "/comment"
)

// lena is the first user of the app.
var lena = models.UserRef{Type: "user", ID: "1"}

// adding gives the app two routes without the checks of the API: a file for report 1, and one for its comment 1.
var adding = laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
	storage := files.Storage{Policy: files.Policy{MaxFiles: 1}, Disk: "local", Directory: "feedback"}
	options.Routes.Web = func(route *routing.Router, _ *config.Config) {
		route.Post(toReport, take(func(r *web.Request, file *web.Upload) (*models.Attachment, error) {
			return storage.AddToReport(r, file, "", models.Report{ID: 1, Reporter: lena})
		}))
		route.Post(toComment, take(func(r *web.Request, file *web.Upload) (*models.Attachment, error) {
			return storage.AddToComment(r, file, "", models.Comment{ID: 1, ReportID: 1, Author: lena, AuthorRole: models.RoleReporter})
		}))
	}
})

func take(add func(r *web.Request, file *web.Upload) (*models.Attachment, error)) web.Handler {
	return func(r *web.Request) *web.Response {
		form, err := r.Bind[struct {
			File *web.Upload `json:"file"`
		}]()
		if err != nil {
			return web.Fail(err)
		}
		_, err = add(r, form.File)
		if errors.Is(err, files.ErrFull) {
			return web.Abort(http.StatusInsufficientStorage)
		}
		if err != nil {
			return web.Fail(err)
		}

		return web.NoContent()
	}
}

func add(client *laraveltest.Client, to string) *webtest.Response {
	return client.Upload(to, nil, webtest.FakeImage("file", "a.png", 1, 1))
}

func TestAFileWithoutARowIsRemoved(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, adding)

	// The report was deleted while its file was on the way.
	add(client, toReport).AssertNotFound()

	if left := testapp.StoredFiles(t, client); len(left) != 0 {
		t.Errorf("the disk still has %v", left)
	}
}

func TestAFileThatMayHaveARowStays(t *testing.T) {
	t.Parallel()
	var reported []string
	client := testapp.NewIsolated(t, adding, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Errors.Report = func(_ context.Context, err error) { reported = append(reported, err.Error()) }
	}))
	if err := schema.Drop(client.Context(), "feedback_attachments"); err != nil {
		t.Fatal(err)
	}

	add(client, toReport).AssertNotFound()

	left := testapp.StoredFiles(t, client)
	if len(left) != 1 {
		t.Fatalf("the disk has %v, want the file that nobody could look up", left)
	}
	if len(reported) != 1 || !strings.Contains(reported[0], left[0]) {
		t.Errorf("the app reported %v, want an error about %s", reported, left[0])
	}
}

func TestAnUploadThatIsCutOffLeavesNoFile(t *testing.T) {
	t.Parallel()
	requests := make(chan string, 9)
	client := testapp.New(t, testapp.RemoteDisk(t, func(_ http.ResponseWriter, r *http.Request) {
		requests <- r.Method + " " + r.URL.Path
		if r.Method == http.MethodPut {
			// The file is there, but nobody hears of it.
			io.Copy(io.Discard, r.Body)
			<-r.Context().Done()
		}
	}), laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Routes.Web = func(route *routing.Router, _ *config.Config) {
			route.Post(toReport, take(func(r *web.Request, file *web.Upload) (*models.Attachment, error) {
				ctx, cancel := context.WithTimeout(r, 200*time.Millisecond)
				defer cancel()

				return files.Storage{Policy: files.Policy{MaxFiles: 1}, Disk: "remote"}.AddToReport(ctx, file, "", models.Report{ID: 1})
			}))
		}
	}))

	add(client, toReport).AssertStatus(http.StatusInternalServerError)

	var asked []string
	for len(requests) > 0 {
		asked = append(asked, <-requests)
	}
	if len(asked) != 2 || asked[1] != strings.Replace(asked[0], "PUT", "DELETE", 1) {
		t.Errorf("the disk was asked for %v, want the file to go again", asked)
	}
}

// The answer to a commit got lost: the row is there, and the app only sees an error.
func TestTheImageOfASavedReplyStays(t *testing.T) {
	t.Parallel()
	storage := files.Storage{Policy: files.Policy{MaxFiles: 1}, Disk: "local", Directory: "feedback"}
	client := testapp.NewIsolated(t, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Routes.Web = func(route *routing.Router, _ *config.Config) {
			route.Post("/image", take(func(r *web.Request, file *web.Upload) (*models.Attachment, error) {
				return nil, storage.Save(r, file, 1, func(ctx context.Context, written []models.Attachment) error {
					image := models.PreparedReply{
						ReportID:   1,
						Body:       "Fixed.",
						Outcome:    models.StatusResolved,
						State:      models.ReplyDraft,
						PreparedBy: models.UserRef{Type: "App\\Models\\User", ID: "1"},
						ImagePath:  &written[0].Path,
					}
					if err := model.Create(ctx, &image); err != nil {
						return err
					}
					_, err := db.Exec(ctx, "commit")

					return errors.Join(err, errors.New("the connection is gone"))
				})
			}))
		}
	}))

	testapp.CreateReport(t, client, testapp.CreateUser(t, client, testapp.User{}), models.Report{ID: 1})

	add(client, "/image").AssertStatus(http.StatusInternalServerError)

	if left := testapp.StoredFiles(t, client); len(left) != 1 {
		t.Errorf("the disk has %v, want the image of the reply", left)
	}
}

func TestFilesThatArriveTogether(t *testing.T) {
	t.Parallel()
	client := testapp.NewIsolated(t, adding)
	user := testapp.CreateUser(t, client, testapp.User{ID: 1})
	testapp.CreateReport(t, client, user, models.Report{ID: 1})
	testapp.CreateComment(t, client, user, models.Comment{ID: 1, ReportID: 1})

	var group sync.WaitGroup
	var added, full atomic.Int64
	for range 8 {
		for _, to := range []string{toReport, toComment} {
			group.Go(func() {
				switch add(client.NewBrowser(), to).Status {
				case http.StatusNoContent:
					added.Add(1)
				case http.StatusInsufficientStorage:
					full.Add(1)
				}
			})
		}
	}
	group.Wait()

	if added.Load() != 2 || full.Load() != 14 {
		t.Errorf("%d files were added and %d refused, want 2 and 14", added.Load(), full.Load())
	}
	if kept := testapp.StoredFiles(t, client); len(kept) != 2 {
		t.Errorf("the disk has %v, want a file of the report and one of the comment", kept)
	}
	client.AssertDatabaseCount("feedback_attachments", 2)
	client.AssertDatabaseHas("feedback_attachments", map[string]any{"feedback_item_id": 1, "feedback_comment_id": 1})
}
