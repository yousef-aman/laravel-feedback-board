package handlers_test

import (
	"context"
	"errors"
	"net/http"
	"net/url"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/eventtest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/webtest"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// resolved is a report of the user that asks whether its problem is fixed since three hours before noon.
func resolved(t *testing.T, client *laraveltest.Client, user *testapp.User) models.Report {
	t.Helper()
	client.TravelTo(noon)

	return testapp.CreateReport(t, client, user, models.Report{
		Status:             models.StatusResolved,
		ResolvedAt:         new(noon.Add(-3 * time.Hour)),
		ReporterActivityAt: new(noon.Add(-3 * time.Hour)),
		Assignee:           models.UserRef{Type: "user", ID: "7"},
		CreatedAt:          noon.Add(-24 * time.Hour),
		UpdatedAt:          noon.Add(-24 * time.Hour),
	})
}

const askedAt = "2026-10-31T09:00:00+00:00"

func answer(client *laraveltest.Client, report models.Report, body map[string]any) *webtest.Response {
	return client.PostJSON(reportPath(report)+"/answer", body)
}

func answered(t *testing.T, res *webtest.Response) reporterReport {
	t.Helper()
	var answer struct{ Data reporterReport }
	decode(t, res.Body, &answer)

	return answer.Data
}

func actionsOf(t *testing.T, client *laraveltest.Client, report models.Report) []models.Activity {
	t.Helper()
	lines, err := model.Query[models.Activity]().WhereEq("feedback_item_id", report.ID).OrderBy("id").Get(client.Context())
	if err != nil {
		t.Fatal(err)
	}

	return lines
}

// recorded keeps what listeners hear, in its order.
func recorded(heard *[]any) laraveltest.Option {
	var mutex sync.Mutex
	hear := func(event any) error {
		mutex.Lock()
		defer mutex.Unlock()
		*heard = append(*heard, event)

		return nil
	}

	return laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Listeners = append(options.Listeners,
			laravel.Listen(func(_ context.Context, e events.Replied) error { return hear(e) }),
			laravel.Listen(func(_ context.Context, e events.StatusChanged) error { return hear(e) }),
			laravel.Listen(func(_ context.Context, e events.Reopened) error { return hear(e) }),
		)
	})
}

func TestTheReporterConfirmsTheFix(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := resolved(t, client, lena)
	told := eventtest.New(client, eventtest.Only(events.Replied{}, events.StatusChanged{}, events.Reopened{}))

	shown := openReport(t, client.ActingAs(lena), report)
	if textOf(shown.AskedAt) != askedAt {
		t.Fatalf("the report asks about %q, want %s", textOf(shown.AskedAt), askedAt)
	}
	got := answered(t, answer(client.ActingAs(lena), report, map[string]any{"fixed": true, "asked_at": shown.AskedAt, "note": "Not read."}).AssertOK())
	if !got.Confirmed || got.AskedAt != nil || got.Status != models.StatusResolved || len(got.Comments) != 0 {
		t.Errorf("the answer is %+v", got)
	}

	stored := client.Find[models.Report](report.ID)
	if stored.ReporterAnswer == nil || *stored.ReporterAnswer != models.AnswerFixed || !stored.ReporterAnsweredAt.Equal(noon) || stored.ResolvedAt == nil {
		t.Errorf("the report was stored as %+v", stored)
	}
	if !stored.ReporterActivityAt.Equal(*report.ReporterActivityAt) {
		t.Errorf("the latest news for the reporter is of %v, want %v", stored.ReporterActivityAt, report.ReporterActivityAt)
	}
	lines := actionsOf(t, client, report)
	if len(lines) != 1 || lines[0].Action != models.ActionReporterConfirmed || lines[0].Actor != lena.Ref() || lines[0].Properties != nil {
		t.Errorf("the history has %+v", lines)
	}
	told.AssertNothingDispatched()
}

func TestTheReporterReopensTheReport(t *testing.T) {
	t.Parallel()
	for name, test := range map[string]struct {
		body map[string]any
		note string
	}{
		"with a note":      {map[string]any{"fixed": false, "asked_at": askedAt, "note": "Only the first page is right."}, "Only the first page is right."},
		"without a note":   {map[string]any{"fixed": false, "asked_at": "2026-10-31T09:00:00Z"}, ""},
		"with a blank one": {map[string]any{"fixed": "0", "asked_at": askedAt, "note": " \n\u00a0 "}, ""},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			var heard []any
			client := testapp.NewIsolated(t, recorded(&heard))
			lena := testapp.CreateUser(t, client, testapp.User{})
			report := resolved(t, client, lena)

			got := answered(t, answer(client.ActingAs(lena), report, test.body).AssertOK())
			if got.Status != models.StatusInReview || got.Confirmed || got.AskedAt != nil {
				t.Errorf("the answer is %+v", got)
			}

			stored := client.Find[models.Report](report.ID)
			if stored.Status != models.StatusInReview || stored.ResolvedAt != nil || stored.Assignee != report.Assignee || !stored.ReporterActivityAt.Equal(noon) ||
				stored.ReporterAnswer == nil || *stored.ReporterAnswer != models.AnswerNotFixed || !stored.ReporterAnsweredAt.Equal(noon) {
				t.Errorf("the report was stored as %+v", stored)
			}

			var commentID int64
			wantHeard := []any{events.StatusChanged{ReportID: report.ID, From: "resolved", To: "in_review", ActorID: string(lena.Ref().ID)}}
			wantActions := []models.Action{models.ActionStatusChanged, models.ActionReporterReopened}
			if test.note != "" {
				if len(got.Comments) != 1 || got.Comments[0].Body != test.note || !got.Comments[0].Mine {
					t.Fatalf("the report has the comments %+v", got.Comments)
				}
				comment := client.Find[models.Comment](got.Comments[0].ID)
				if comment.Author != lena.Ref() || comment.AuthorRole != models.RoleReporter || comment.IsInternal {
					t.Errorf("the note was stored as %+v", comment)
				}
				commentID = comment.ID
				wantHeard = slices.Insert(wantHeard, 0, any(events.Replied{ReportID: report.ID, CommentID: commentID, Quiet: true}))
				wantActions = slices.Insert(wantActions, 0, models.ActionReplied)
			} else if len(got.Comments) != 0 {
				t.Errorf("the report has the comments %+v, want none", got.Comments)
			}
			wantHeard = append(wantHeard, events.Reopened{ReportID: report.ID, CommentID: commentID})
			if !slices.Equal(heard, wantHeard) {
				t.Errorf("listeners heard\n%+v\nwant\n%+v", heard, wantHeard)
			}

			lines := actionsOf(t, client, report)
			var actions []models.Action
			for _, line := range lines {
				actions = append(actions, line.Action)
				if line.Actor != lena.Ref() {
					t.Errorf("%s was done by %+v", line.Action, line.Actor)
				}
			}
			if !slices.Equal(actions, wantActions) {
				t.Errorf("the history has %v, want %v", actions, wantActions)
			}
			var logged int64
			if last := lines[len(lines)-1]; last.Properties != nil {
				logged = last.Properties.V.CommentID
			}
			if logged != commentID {
				t.Errorf("the history names the comment %d, want %d", logged, commentID)
			}
		})
	}
}

func TestALateAnswer(t *testing.T) {
	t.Parallel()
	for name, test := range map[string]struct {
		meanwhile func(t *testing.T, client *laraveltest.Client, user *testapp.User, report models.Report)
		status    models.Status
		asked     string
		confirmed bool
	}{
		"moved by a developer": {func(t *testing.T, client *laraveltest.Client, _ *testapp.User, report models.Report) {
			set(t, client, report, db.Values{"status": models.StatusInProgress, "resolved_at": nil})
		}, models.StatusInProgress, "", false},
		"answered yes in another tab": {func(t *testing.T, client *laraveltest.Client, user *testapp.User, report models.Report) {
			answer(client.ActingAs(user), report, map[string]any{"fixed": true, "asked_at": askedAt}).AssertOK()
		}, models.StatusResolved, "", true},
		"answered no in another tab": {func(t *testing.T, client *laraveltest.Client, user *testapp.User, report models.Report) {
			answer(client.ActingAs(user), report, map[string]any{"fixed": false, "asked_at": askedAt}).AssertOK()
		}, models.StatusInReview, "", false},
		"resolved again": {func(t *testing.T, client *laraveltest.Client, _ *testapp.User, report models.Report) {
			set(t, client, report, db.Values{"resolved_at": noon.Add(-time.Hour)})
		}, models.StatusResolved, "2026-10-31T11:00:00+00:00", false},
		"after two weeks": {func(_ *testing.T, client *laraveltest.Client, _ *testapp.User, _ models.Report) {
			client.TravelTo(noon.Add(-3*time.Hour).AddDate(0, 0, 14))
		}, models.StatusResolved, "", false},
	} {
		for _, fixed := range []bool{true, false} {
			t.Run(name, func(t *testing.T) {
				t.Parallel()
				client := testapp.New(t)
				lena := testapp.CreateUser(t, client, testapp.User{})
				report := resolved(t, client, lena)
				test.meanwhile(t, client, lena, report)
				before, lines := client.Find[models.Report](report.ID), len(actionsOf(t, client, report))
				told := eventtest.New(client, eventtest.Only(events.Replied{}, events.StatusChanged{}, events.Reopened{}))

				late := answer(client.ActingAs(lena), report, map[string]any{"fixed": fixed, "asked_at": askedAt, "note": "Still wrong."}).AssertConflict().
					AssertJSONPath("code", "late").
					AssertJSONPath("message", "This report has changed since you opened it. This is how it stands now.")

				got := answered(t, late)
				if got.ID != report.ID || got.Status != test.status || textOf(got.AskedAt) != test.asked || got.Confirmed != test.confirmed {
					t.Errorf("the answer shows %+v", got)
				}
				after := client.Find[models.Report](report.ID)
				if after.ReporterReadAt == nil || !after.ReporterReadAt.Equal(client.Now()) {
					t.Errorf("the report was read at %v, want now", after.ReporterReadAt)
				}
				if after.Status != before.Status || !sameTime(after.ResolvedAt, before.ResolvedAt) || !sameTime(after.ReporterAnsweredAt, before.ReporterAnsweredAt) || !after.UpdatedAt.Equal(before.UpdatedAt) {
					t.Errorf("the report was changed from\n%+v\nto\n%+v", before, after)
				}
				if got := len(actionsOf(t, client, report)); got != lines {
					t.Errorf("the history has %d lines, want %d", got, lines)
				}
				client.AssertDatabaseEmpty("feedback_comments")
				told.AssertNothingDispatched()
			})
		}
	}
}

func set(t *testing.T, client *laraveltest.Client, report models.Report, values db.Values) {
	t.Helper()
	if err := model.Update(client.Context(), &report, values); err != nil {
		t.Fatal(err)
	}
}

func sameTime(a, b *time.Time) bool {
	return a == nil && b == nil || a != nil && b != nil && a.Equal(*b)
}

func TestTheFieldsOfAnAnswerAreChecked(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := resolved(t, client, lena)

	for name, test := range map[string]struct {
		field string
		value any
	}{
		"no answer":          {"fixed", nil},
		"another answer":     {"fixed", "maybe"},
		"no time":            {"asked_at", nil},
		"no real time":       {"asked_at", "last week-ish"},
		"a list as the time": {"asked_at", []string{"2026-10-31"}},
		"a list as the note": {"note", []string{"a"}},
		"too long a note":    {"note", strings.Repeat("a", 16001)},
	} {
		t.Run(name, func(t *testing.T) {
			body := map[string]any{"fixed": true, "asked_at": askedAt, test.field: test.value}
			onlyInvalid(t, answer(client.ActingAs(lena), report, body), test.field)
		})
	}
	if stored := client.Find[models.Report](report.ID); stored.ReporterAnswer != nil || stored.ReporterReadAt != nil {
		t.Errorf("the report was stored as %+v", stored)
	}

	form := url.Values{"fixed": {"1"}, "asked_at": {askedAt}}
	client.ActingAs(lena).WithHeader("Accept", "application/json").Post(reportPath(report)+"/answer", form).
		AssertOK().AssertJSONPath("data.confirmed", true)
}

func TestTwoAnswersAtTheSameTime(t *testing.T) {
	t.Parallel()
	client := testapp.NewIsolated(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	for range 5 {
		report := resolved(t, client, lena)
		var statuses [2]int
		var group sync.WaitGroup
		for i, fixed := range []bool{true, false} {
			group.Go(func() {
				statuses[i] = answer(client.ActingAs(lena), report, map[string]any{"fixed": fixed, "asked_at": askedAt, "note": "No."}).Status
			})
		}
		group.Wait()

		first, comments, lines := models.AnswerFixed, 0, 1
		if statuses[1] == http.StatusOK {
			first, comments, lines = models.AnswerNotFixed, 1, 3
		}
		slices.Sort(statuses[:])
		if statuses != [2]int{http.StatusOK, http.StatusConflict} {
			t.Fatalf("the answers got %v", statuses)
		}
		if stored := client.Find[models.Report](report.ID); *stored.ReporterAnswer != first {
			t.Errorf("%s was stored, want %s", *stored.ReporterAnswer, first)
		}
		if got := len(commentsOf(t, client, report)); got != comments {
			t.Errorf("there are %d comments, want %d", got, comments)
		}
		if got := len(actionsOf(t, client, report)); got != lines {
			t.Errorf("the history has %d lines, want %d", got, lines)
		}
	}
}

func TestAnAnswerThatFailsHalfway(t *testing.T) {
	t.Parallel()
	var heard []any
	var lines int
	stop := func() {}
	client := testapp.NewIsolated(t, recorded(&heard), laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.QueryListener = func(_ context.Context, query db.ExecutedQuery) {
			if strings.HasPrefix(query.SQL, "insert") && strings.Contains(query.SQL, "feedback_activities") {
				// The answer itself comes after the lines for the note and the status.
				if lines++; lines == 2 {
					stop()
				}
			}
		}
	}))
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := resolved(t, client, lena)
	ctx, cancel := context.WithCancel(client.Context())
	stop = cancel

	verdict := reports.Verdict{AskedAt: noon.Add(-3 * time.Hour), Note: "Still broken."}
	if err := reports.Answer(ctx, report.ID, verdict); !errors.Is(err, context.Canceled) {
		t.Fatalf("it gave %v, want the end of the request", err)
	}

	if stored := client.Find[models.Report](report.ID); stored.Status != models.StatusResolved || !stored.ReporterActivityAt.Equal(*report.ReporterActivityAt) {
		t.Errorf("the report was stored as %+v", stored)
	}
	client.AssertDatabaseEmpty("feedback_comments").AssertDatabaseEmpty("feedback_activities")
	if len(heard) != 0 {
		t.Errorf("listeners heard %+v", heard)
	}
}

func TestAnAnswerInsideAnotherTransaction(t *testing.T) {
	t.Parallel()
	errUndo := errors.New("undo")
	for _, end := range []error{nil, errUndo} {
		var heard []any
		client := testapp.NewIsolated(t, recorded(&heard))
		report := resolved(t, client, testapp.CreateUser(t, client, testapp.User{}))

		err := db.Transaction(client.Context(), func(ctx context.Context) error {
			if err := reports.Answer(ctx, report.ID, reports.Verdict{AskedAt: noon.Add(-3 * time.Hour)}); err != nil {
				return err
			}
			if len(heard) != 0 {
				t.Errorf("listeners heard %+v before the end", heard)
			}

			return end
		})
		if !errors.Is(err, end) {
			t.Fatal(err)
		}

		status, count := models.StatusInReview, 2
		if end != nil {
			status, count = models.StatusResolved, 0
		}
		if stored := client.Find[models.Report](report.ID); stored.Status != status || len(heard) != count {
			t.Errorf("after %v the report is %s and listeners heard %+v", end, stored.Status, heard)
		}
	}
}

func TestRepliesAndAnswersShareALimit(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	yara := testapp.CreateUser(t, client, testapp.User{Email: "yara@example.test"})
	report, other := resolved(t, client, lena), resolved(t, client, yara)

	for range 10 {
		sendReply(client.ActingAs(lena), repliesPath(report)).AssertCreated()
		answer(client.ActingAs(lena), report, nil).AssertUnprocessable()
	}
	sendReply(client.ActingAs(lena), repliesPath(report)).AssertTooManyRequests()
	answer(client.ActingAs(lena), report, nil).AssertTooManyRequests()
	sendReply(client.ActingAs(yara), repliesPath(other)).AssertCreated()
}
