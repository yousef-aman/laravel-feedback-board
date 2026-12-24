package files_test

import (
	"context"
	"errors"
	"net/http"
	"strings"
	"sync"
	"sync/atomic"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/laraveltest"
	"go.laravel.com/routing"
	"go.laravel.com/schema"
	"go.laravel.com/web"
	"go.laravel.com/webtest"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// adding gives the app a route that adds a file to report 1, which takes one, without the checks of the API.
var adding = laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
	storage := files.Storage{Policy: files.Policy{MaxFiles: 1}, Disk: "local", Directory: "feedback"}
	options.Routes.Web = func(route *routing.Router, _ *config.Config) {
		route.Post("/add", func(r *web.Request) *web.Response {
			form, err := r.Bind[struct {
				File *web.Upload `json:"file"`
			}]()
			if err != nil {
				return web.Fail(err)
			}
			_, err = storage.Add(r, form.File, models.Report{ID: 1})
			if errors.Is(err, files.ErrFull) {
				return web.Abort(http.StatusInsufficientStorage)
			}
			if err != nil {
				return web.Fail(err)
			}

			return web.NoContent()
		})
	}
})

func add(client *laraveltest.Client) *webtest.Response {
	return client.Upload("/add", nil, webtest.FakeImage("file", "a.png", 1, 1))
}

func TestAFileWithoutARowIsRemoved(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, adding)

	// The report was deleted while its file was on the way.
	add(client).AssertNotFound()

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

	add(client).AssertNotFound()

	left := testapp.StoredFiles(t, client)
	if len(left) != 1 {
		t.Fatalf("the disk has %v, want the file that nobody could look up", left)
	}
	if len(reported) != 1 || !strings.Contains(reported[0], left[0]) {
		t.Errorf("the app reported %v, want an error about %s", reported, left[0])
	}
}

func TestFilesThatArriveTogether(t *testing.T) {
	t.Parallel()
	client := testapp.NewIsolated(t, adding)
	testapp.CreateReport(t, client, testapp.CreateUser(t, client, testapp.User{}), models.Report{ID: 1})

	var group sync.WaitGroup
	var added, full atomic.Int64
	for range 8 {
		group.Go(func() {
			switch add(client.NewBrowser()).Status {
			case http.StatusNoContent:
				added.Add(1)
			case http.StatusInsufficientStorage:
				full.Add(1)
			}
		})
	}
	group.Wait()

	if added.Load() != 1 || full.Load() != 7 {
		t.Errorf("%d files were added and %d refused, want 1 and 7", added.Load(), full.Load())
	}
	if kept := testapp.StoredFiles(t, client); len(kept) != 1 {
		t.Errorf("the disk has %v, want one file", kept)
	}
	client.AssertDatabaseCount("feedback_attachments", 1)
}
