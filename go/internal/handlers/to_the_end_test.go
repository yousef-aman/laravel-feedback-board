package handlers_test

import (
	"context"
	"fmt"
	"net/url"
	"slices"
	"strings"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/eventtest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/webtest"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

type browserKey struct{}

// goesAway ends the context of a request from [desk.leaving] as soon as it has written the first row.
var goesAway = laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
	options.QueryListener = func(ctx context.Context, query db.ExecutedQuery) {
		leave, _ := ctx.Value(browserKey{}).(context.CancelFunc)
		if leave != nil && strings.Contains(query.SQL, "feedback_") && !strings.HasPrefix(query.SQL, "select") {
			leave()
		}
	}
})

// leaving is a browser that is closed while its change is saved.
func (d desk) leaving(user *testapp.User) *laraveltest.Client {
	return d.ActingAs(user).WithHeader("Accept", "application/json").WithContext(func(ctx context.Context) context.Context {
		ctx, leave := context.WithCancel(ctx)

		return context.WithValue(ctx, browserKey{}, leave)
	})
}

func TestAChangeIsFinishedWhenTheBrowserGoesAway(t *testing.T) {
	t.Parallel()
	photo := webtest.FakeImage("file", "photo.png", 2, 2)
	image := "feedback-board/prepared/after.png"

	for name, act := range map[string]struct {
		do    func(desk desk, report models.Report)
		told  string
		files int
	}{
		"a new report": {
			do: func(desk desk, _ models.Report) {
				desk.leaving(desk.lena).PostJSON(reportsPath, map[string]any{"type": "bug", "title": "Save fails"}).AssertCreated()
			},
			told: "events.Created",
		},
		"a file": {
			do: func(desk desk, report models.Report) {
				upload(desk.leaving(desk.lena), report, photo).AssertCreated()
			},
			files: 1,
		},
		"a reply with an image": {
			do: func(desk desk, report models.Report) {
				replyWithFile(desk.leaving(desk.lena), report, url.Values{"body": {"It works again"}}, photo).AssertCreated()
			},
			told:  "events.Replied",
			files: 1,
		},
		"the next image of a reply": {
			do: func(desk desk, report models.Report) {
				comment := desk.comment(desk.lena, models.Comment{ReportID: report.ID})
				uploadForComment(desk.leaving(desk.lena), comment, photo).AssertCreated()
			},
			files: 1,
		},
		"an answer": {
			do: func(desk desk, report models.Report) {
				desk.change(report, "/status", map[string]any{"status": "resolved", "shown": "new"}).AssertOK()
				asked := openReport(desk.t, desk.ActingAs(desk.lena), report).AskedAt
				answer(desk.leaving(desk.lena), report, map[string]any{"fixed": false, "asked_at": asked, "note": "It fails again"}).AssertOK()
			},
			told: "events.StatusChanged events.Replied events.StatusChanged events.Reopened",
		},
		"a move": {
			do: func(desk desk, report models.Report) {
				desk.leaving(desk.omar).PostJSON(developerPath(report)+"/status", map[string]any{"status": "closed", "shown": "new"}).AssertOK()
			},
			told: "events.StatusChanged",
		},
		"a comment of a developer": {
			do: func(desk desk, report models.Report) {
				desk.leaving(desk.omar).
					Upload(developerPath(report)+"/comments", url.Values{"body": {"Which browser?"}, "internal": {"0"}}, photo).AssertCreated()
			},
			told:  "events.Replied",
			files: 1,
		},
		"a prepared reply": {
			do: func(desk desk, report models.Report) {
				desk.prepared(models.PreparedReply{ReportID: report.ID, ImagePath: &image})
				shown := desk.open(desk.omar, report).Prepared
				desk.leaving(desk.omar).PostJSON(developerPath(report)+"/prepared/send", map[string]any{"fingerprint": shown.Fingerprint}).AssertOK()
			},
			told:  "events.Replied events.StatusChanged",
			files: 1,
		},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			desk := newDesk(t, withOutcomes(), goesAway)
			report := desk.report(models.Report{})
			told := eventtest.New(desk.Client, eventtest.Only(events.Created{}, events.Replied{}, events.StatusChanged{}, events.Reopened{}))

			act.do(desk, report)

			var heard []string
			for _, event := range told.Dispatched[any]() {
				heard = append(heard, fmt.Sprintf("%T", event))
			}
			if got := strings.Join(heard, " "); got != act.told {
				t.Errorf("listeners heard %q, want %q", got, act.told)
			}
			rows, err := model.Query[models.Attachment]().Get(desk.Context())
			if err != nil {
				t.Fatal(err)
			}
			paths := make([]string, 0, len(rows))
			for _, row := range rows {
				paths = append(paths, row.Path)
			}
			if stored := testapp.StoredFiles(t, desk.Client); len(rows) != act.files || !slices.Equal(stored, paths) {
				t.Errorf("the disk has %v and the table %v, want %d in both", stored, paths, act.files)
			}
		})
	}
}
