package handlers_test

import (
	"context"
	"errors"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/eventtest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/webtest"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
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
