package handlers_test

import (
	"context"
	"errors"
	"net/url"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/eventtest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/webtest"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// sendReport sends the same report each time.
func sendReport(client *laraveltest.Client, key string) *webtest.Response {
	return client.WithHeader("Idempotency-Key", key).PostJSON(reportsPath, body(nil))
}

func TestAReportThatIsSentTwice(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))
	yara := client.ActingAs(testapp.CreateUser(t, client, testapp.User{Email: "yara@example.test"}))
	dispatched := eventtest.New(client, eventtest.Only(events.Created{}))

	first := sendReport(lena, "a1b2").AssertCreated()
	if repeat := sendReport(lena, "a1b2").AssertCreated(); repeat.Body != first.Body {
		t.Errorf("the repeat got\n%s\nwant\n%s", repeat.Body, first.Body)
	}
	client.AssertDatabaseCount("feedback_items", 1)
	client.AssertDatabaseCount("feedback_activities", 1)
	dispatched.AssertDispatchedTimes[events.Created](1)

	sendReport(lena, "c3d4").AssertCreated()
	sendReport(yara, "a1b2").AssertCreated()
	client.AssertDatabaseCount("feedback_items", 3)
}

func TestARepeatedRequestIsCheckedAgain(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	sendReport(client.ActingAs(lena), "a1b2").AssertCreated()

	client.ActingAs(lena).WithHeader("Idempotency-Key", "a1b2").PostJSON(reportsPath, body(map[string]any{"type": "nope"})).AssertUnprocessable()
	lena.CannotReport = true
	sendReport(client.ActingAs(lena), "a1b2").AssertForbidden()
}

func TestAListenerThatFailsAfterTheWork(t *testing.T) {
	t.Parallel()
	errDown := errors.New("the CRM is down")
	client := testapp.NewIsolated(t, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Listeners = append(options.Listeners, laravel.Listen(func(context.Context, events.Created) error { return errDown }))
	}))
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))

	first := sendReport(lena, "a1b2").AssertCreated()
	client.AssertReported(errDown)
	if repeat := sendReport(lena, "a1b2").AssertCreated(); repeat.Body != first.Body {
		t.Errorf("the repeat got\n%s\nwant\n%s", repeat.Body, first.Body)
	}
	client.AssertDatabaseCount("feedback_items", 1)
}

// replyAgain sends the same reply each time.
func replyAgain(client *laraveltest.Client, report models.Report) *webtest.Response {
	return replyWithFile(client.WithHeader("Idempotency-Key", "a1b2"), report, url.Values{"body": {"Like this."}}, screenshot("a.png"))
}

func TestAReplyThatIsSentTwice(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	user := testapp.CreateUser(t, client, testapp.User{})
	lena := client.ActingAs(user)
	report := testapp.CreateReport(t, client, user, models.Report{})
	told := eventtest.New(client, eventtest.Only(events.Replied{}))

	first, repeat := replyOf(t, replyAgain(lena, report)), replyOf(t, replyAgain(lena, report))
	if repeat.CommentID != first.CommentID || len(repeat.Report.Comments) != 1 {
		t.Errorf("the repeat got %+v, want the comment %d alone", repeat, first.CommentID)
	}
	client.AssertDatabaseCount("feedback_comments", 1).AssertDatabaseCount("feedback_attachments", 1)
	told.AssertDispatchedTimes[events.Replied](1)
	if got := testapp.StoredFiles(t, client); len(got) != 1 {
		t.Errorf("the disk has %v", got)
	}

	// The key counts for one thing to do, on one report.
	other := testapp.CreateReport(t, client, user, models.Report{})
	replyAgain(lena, other).AssertCreated()
	sendReport(lena, "a1b2").AssertCreated()
	client.AssertDatabaseCount("feedback_comments", 2).AssertDatabaseCount("feedback_items", 3)
}

func TestAListenerThatFailsLeavesTheReplyWithItsImage(t *testing.T) {
	t.Parallel()
	errDown := errors.New("the CRM is down")
	client := testapp.NewIsolated(t, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Listeners = append(options.Listeners, laravel.Listen(func(context.Context, events.Replied) error { return errDown }))
	}))
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})

	first := replyOf(t, replyAgain(client.ActingAs(lena), report))
	client.AssertReported(errDown)
	if repeat := replyOf(t, replyAgain(client.ActingAs(lena), report)); repeat.CommentID != first.CommentID {
		t.Errorf("the repeat got the comment %d, want %d", repeat.CommentID, first.CommentID)
	}
	client.AssertDatabaseCount("feedback_comments", 1).AssertDatabaseCount("feedback_attachments", 1)
	if got := testapp.StoredFiles(t, client); len(got) != 1 {
		t.Errorf("the disk has %v", got)
	}
}
