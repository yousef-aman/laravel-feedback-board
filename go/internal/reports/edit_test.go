package reports_test

import (
	"context"
	"errors"
	"net/http"
	"slices"
	"strings"
	"testing"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// withStatements collects the queries about the board.
func withStatements(statements *[]string) laraveltest.Option {
	return laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.QueryListener = func(_ context.Context, query db.ExecutedQuery) {
			if strings.Contains(query.SQL, "feedback_") {
				*statements = append(*statements, strings.NewReplacer(`"`, "", "`", "").Replace(query.SQL))
			}
		}
	})
}

// A read before the lock would give the text of that moment on MySQL, also after the lock.
func TestAnEditTakesTheLockBeforeItReadsTheText(t *testing.T) {
	t.Parallel()
	var statements []string
	d := newDesk(t, testapp.New(t, withStatements(&statements)))
	report := d.report(models.Report{})
	comment := testapp.CreateComment(t, d.Client, d.lena, models.Comment{ReportID: report.ID})

	for name, test := range map[string]struct {
		edit  func() error
		reads []string
	}{
		"a report": {
			func() error {
				return reports.EditReport(d.Context(), report.ID, reports.Edit{Title: "New", Format: models.FormatPlain}, d.lena.Ref())
			},
			[]string{"feedback_items"},
		},
		"a comment": {
			func() error {
				return reports.EditComment(d.Context(), comment, reports.Edit{Text: new("New"), Format: models.FormatPlain}, d.lena.Ref())
			},
			[]string{"feedback_items", "feedback_comments"},
		},
	} {
		statements = nil
		d.must(test.edit())

		if len(statements) <= len(test.reads) {
			t.Fatalf("%s: the edit asked only %q", name, statements)
		}
		for i, table := range test.reads {
			if !strings.HasPrefix(statements[i], "select ") || !strings.Contains(statements[i], " from "+table+" ") {
				t.Errorf("%s: query %d is %q, want one that reads %s", name, i, statements[i], table)
			}
			if db.From(d.Context()).Dialect() != db.SQLite && !strings.HasSuffix(statements[i], " for update") {
				t.Errorf("%s: a read without a lock: %s", name, statements[i])
			}
		}
	}
}

func TestOneOfTwoEditsAtTheSameTimeIsRefused(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.NewIsolated(t))
	report := d.report(models.Report{})
	comment := testapp.CreateComment(t, d.Client, d.lena, models.Comment{ReportID: report.ID, Body: "Before"})

	for name, test := range map[string]struct {
		edit func(text string) error
		text func() string
	}{
		"a report": {
			func(text string) error {
				return reports.EditReport(d.Context(), report.ID, reports.Edit{Title: text, Format: models.FormatPlain}, d.lena.Ref())
			},
			func() string { return d.stored(report).Title },
		},
		"a comment": {
			func(text string) error {
				return reports.EditComment(d.Context(), comment, reports.Edit{Text: &text, Format: models.FormatPlain}, d.lena.Ref())
			},
			func() string { return d.Find[models.Comment](comment.ID).Body },
		},
	} {
		written := []string{"One", "Two", "Three", "Four"}
		var edits []func() error
		for _, text := range written {
			edits = append(edits, func() error { return test.edit(text) })
		}
		failed := together(edits...)

		stored := slices.Index(failed, nil)
		if stored < 0 || test.text() != written[stored] {
			t.Fatalf("%s says %q after the edits gave %v", name, test.text(), failed)
		}
		for i, err := range failed {
			if i != stored && !errors.Is(err, reports.ErrTextChanged) {
				t.Errorf("%s: an edit gave %v, want %v", name, err, reports.ErrTextChanged)
			}
		}
	}
}

func TestTheTimeOfAnEditAlwaysMoves(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	noon := time.Date(2026, 10, 31, 12, 0, 0, 0, time.UTC)
	report := d.report(models.Report{})

	for i, test := range []struct{ now, want time.Time }{
		{noon.Add(900 * time.Millisecond), noon},
		{noon.Add(950 * time.Millisecond), noon.Add(time.Second)},
		{noon.Add(time.Second), noon.Add(2 * time.Second)},
		// The clock of another server is behind.
		{noon.Add(-time.Minute), noon.Add(3 * time.Second)},
		{noon.Add(time.Minute), noon.Add(time.Minute)},
	} {
		d.TravelTo(test.now)
		seen := ""
		if before := d.stored(report).EditedAt; before != nil {
			seen = before.UTC().Format("2006-01-02T15:04:05+00:00")
		}
		d.must(reports.EditReport(d.Context(), report.ID, reports.Edit{Title: strings.Repeat("a", i+1), Format: models.FormatPlain, Seen: seen}, d.lena.Ref()))

		if got := d.stored(report).EditedAt; !got.Equal(test.want) {
			t.Errorf("edit %d at %s was stored with %s, want %s", i, test.now, got, test.want)
		}
	}
}

func TestAnEditOfSomeoneWhoWasForgottenMeanwhile(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	report := d.report(models.Report{Title: "Save"})
	comment := testapp.CreateComment(t, d.Client, d.lena, models.Comment{ReportID: report.ID, Body: "Before"})
	_, err := reports.Forget(d.Context(), d.lena.Ref())
	d.must(err)

	for _, err := range []error{
		reports.EditReport(d.Context(), report.ID, reports.Edit{Title: "New", Format: models.FormatPlain}, d.lena.Ref()),
		reports.EditComment(d.Context(), comment, reports.Edit{Text: new("New"), Format: models.FormatPlain}, d.lena.Ref()),
	} {
		if web.StatusOf(err) != http.StatusForbidden {
			t.Errorf("the edit gave %v, want a refusal", err)
		}
	}
	if title, body := d.stored(report).Title, d.Find[models.Comment](comment.ID).Body; title != "Save" || body != "Before" {
		t.Errorf("the texts are %q and %q", title, body)
	}
}
