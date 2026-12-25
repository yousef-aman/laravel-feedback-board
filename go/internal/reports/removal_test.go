package reports_test

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"reflect"
	"slices"
	"strings"
	"testing"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// file stores a file on the report, or on one of its comments.
func (d desk) file(path string, report models.Report, comment *models.Comment) {
	d.t.Helper()
	d.must(d.Disk("local").Put(d.Context(), path, []byte("a picture")))
	file := models.Attachment{ReportID: report.ID, Disk: "local", Path: path, OriginalName: "a.png", Size: 9}
	if comment != nil {
		file.CommentID = &comment.ID
	}
	d.must(model.Create(d.Context(), &file))
}

// files checks what is left on the disk and in the table.
func (d desk) files(want ...string) {
	d.t.Helper()
	rows, err := model.Query[models.Attachment]().OrderBy("path").Pluck[string](d.Context(), "path")
	d.must(err)
	stored := testapp.StoredFiles(d.t, d.Client)
	slices.Sort(stored)
	if !slices.Equal(rows, want) || !slices.Equal(stored, want) {
		d.t.Errorf("the table has the files %v and the disk %v, want %v", rows, stored, want)
	}
}

// textOf has every field of a model.
func textOf(t testing.TB, of any) string {
	t.Helper()
	text, err := json.Marshal(of)
	if err != nil {
		t.Fatal(err)
	}

	return string(text)
}

func TestAForgottenReporterLeavesTheReport(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	report := d.report(models.Report{
		ReporterName: new("Lena"), ReporterEmail: new("lena@example.test"), Assignee: d.omar.Ref(),
		Description: new("It fails for Lena"), Status: models.StatusInProgress,
	})
	_, err := db.Table("feedback_items").WhereEq("id", report.ID).Update(d.Context(), db.Values{"meta": `{
		"url": "https://app.test/orders/7?token=abc", "user_agent": "Firefox", "locale": "ar", "screen": {"url": 3},
		"context": {
			"v": 1, "errors": [{"message": "lena@example.test is not valid"}], "app": {"version": "3f2a9c1"},
			"page": {"path": "/orders/7", "route": {"uri": "orders/{order}"}}
		}
	}`})
	d.must(err)
	older := d.report(models.Report{})
	_, err = db.Table("feedback_items").WhereEq("id", older.ID).Update(d.Context(), db.Values{"meta": `[]`})
	d.must(err)
	theirs := testapp.CreateComment(t, d.Client, d.lena, models.Comment{ReportID: report.ID, Body: "Words of Lena"})
	ours := testapp.CreateComment(t, d.Client, d.omar, models.Comment{ReportID: report.ID, IsInternal: true})
	other := testapp.CreateReport(t, d.Client, d.dana, models.Report{Meta: new(db.NewJSON(models.Meta{UserAgent: "Firefox"}))})
	d.file("answer.png", report, &ours)
	d.file("other.png", other, nil)
	d.file("report.png", report, nil)
	d.file("theirs.png", report, &theirs)
	for _, actor := range []*testapp.User{d.lena, d.omar} {
		d.must(model.Create(d.Context(), &models.Activity{ReportID: report.ID, Actor: actor.Ref(), Action: models.ActionReplied}))
	}
	expected, unchanged := d.stored(report), d.stored(other)
	comment, note := d.Find[models.Comment](theirs.ID), d.Find[models.Comment](ours.ID)
	d.Travel(3 * 24 * time.Hour)

	count, err := reports.Forget(d.Context(), d.lena.Ref())

	if err != nil || count != 2 {
		t.Errorf("%d reports were changed, want 2: %v", count, err)
	}
	expected.Reporter, expected.ReporterName, expected.ReporterEmail = models.UserRef{}, nil, nil
	expected.Meta.V.URL, expected.Meta.V.UserAgent, expected.Meta.V.Context.Page.Path = "", "", ""
	comment.Author = models.UserRef{}
	for _, pair := range [][2]string{
		{textOf(t, d.stored(report)), textOf(t, expected)},
		{textOf(t, d.stored(other)), textOf(t, unchanged)},
		{textOf(t, d.Find[models.Comment](theirs.ID)), textOf(t, comment)},
		{textOf(t, d.Find[models.Comment](ours.ID)), textOf(t, note)},
	} {
		if pair[0] != pair[1] {
			t.Errorf("stored is\n%s\nwant\n%s", pair[0], pair[1])
		}
	}
	type meta struct {
		Meta db.JSON[any]
	}
	kept, err := db.Table("feedback_items").WhereEq("id", report.ID).First[meta](d.Context())
	d.must(err)
	want := map[string]any{
		"locale": "ar",
		"screen": map[string]any{"url": 3.0},
		"context": map[string]any{
			"v":    1.0,
			"app":  map[string]any{"version": "3f2a9c1"},
			"page": map[string]any{"route": map[string]any{"uri": "orders/{order}"}},
		},
	}
	if !reflect.DeepEqual(kept.Meta.V, any(want)) {
		t.Errorf("the page of the report is %v, want %v", kept.Meta.V, want)
	}
	if history := d.history(report); history[0].Actor != (models.UserRef{}) || history[1].Actor != d.omar.Ref() {
		t.Errorf("the report was changed by %v and %v, want nobody and Omar", history[0].Actor, history[1].Actor)
	}
	d.files("answer.png", "other.png")

	d.must(reports.AddComment(d.Context(), &models.Comment{ReportID: report.ID, Author: d.omar.Ref(), AuthorRole: models.RoleDeveloper, Body: "Fixed."}))
	d.move(report, models.StatusResolved, d.omar)
}

func TestEveryReportOfADeletedUserIsStripped(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	for range 205 {
		d.report(models.Report{})
	}
	d.must(model.Delete(d.Context(), d.lena))

	for _, want := range []int{205, 0} {
		if count, err := reports.Forget(d.Context(), d.lena.Ref()); err != nil || count != want {
			t.Errorf("%d reports were changed, want %d: %v", count, want, err)
		}
	}
	// Nobody is no person that could be forgotten.
	if count, err := reports.Forget(d.Context(), models.UserRef{Type: "user"}); err != nil || count != 0 {
		t.Errorf("%d reports of nobody were changed: %v", count, err)
	}
	d.AssertDatabaseCount("feedback_items", 205)
}

func TestADeletedReportTakesItsFilesWithIt(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	report, other := d.report(models.Report{}), d.report(models.Report{})
	comment := testapp.CreateComment(t, d.Client, d.omar, models.Comment{ReportID: report.ID})
	d.file("answer.png", report, &comment)
	d.file("other.png", other, nil)
	d.file("report.png", report, nil)
	d.prepared(models.PreparedReply{ReportID: report.ID, State: models.ReplyApproved, ImagePath: new("after.png")})
	d.prepared(models.PreparedReply{ReportID: other.ID})
	d.must(reports.SetPriority(d.Context(), report.ID, new(models.PriorityHigh), d.omar.Ref()))

	for _, want := range []bool{true, false} {
		if found, err := reports.Delete(d.Context(), report.ID); err != nil || found != want {
			t.Errorf("a report was deleted: %v, want %v: %v", found, want, err)
		}
	}

	d.files("other.png")
	for table, count := range map[string]int{
		"feedback_items": 1, "feedback_prepared_replies": 1, "feedback_comments": 0, "feedback_activities": 0,
	} {
		d.AssertDatabaseCount(table, count)
	}
}

func TestARemovalReadsUnderALock(t *testing.T) {
	t.Parallel()
	if os.Getenv("DATABASE_URL") == "" {
		t.Skip("SQLite has no locks on rows")
	}
	var reads []string
	d := newDesk(t, testapp.New(t, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.QueryListener = func(_ context.Context, query db.ExecutedQuery) {
			if strings.HasPrefix(query.SQL, "select") && strings.Contains(query.SQL, "feedback_") {
				reads = append(reads, query.SQL)
			}
		}
	})))
	report := d.report(models.Report{})
	reads = nil

	_, forgetting := reports.Forget(d.Context(), d.lena.Ref())
	_, deleting := reports.Delete(d.Context(), report.ID)

	d.must(errors.Join(forgetting, deleting))
	if len(reads) != 8 {
		t.Errorf("a removal reads %d times, want 8", len(reads))
	}
	for _, read := range reads {
		if !strings.HasSuffix(read, " for update") {
			t.Errorf("a read without a lock: %s", read)
		}
	}
}

func TestFilesStayWhenARemovalIsUndone(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	report := d.report(models.Report{})
	d.file("report.png", report, nil)
	errUndone := errors.New("undone")

	for name, remove := range map[string]func(ctx context.Context) error{
		"forgetting": func(ctx context.Context) error {
			_, err := reports.Forget(ctx, d.lena.Ref())

			return err
		},
		"deleting": func(ctx context.Context) error {
			_, err := reports.Delete(ctx, report.ID)

			return err
		},
	} {
		err := db.Transaction(d.Context(), func(ctx context.Context) error { return errors.Join(remove(ctx), errUndone) })

		if !errors.Is(err, errUndone) || d.stored(report).Reporter != d.lena.Ref() {
			t.Errorf("%s was not undone: %v", name, err)
		}
		d.files("report.png")
	}
}
