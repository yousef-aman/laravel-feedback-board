package handlers_test

import (
	"fmt"
	"math"
	"strings"
	"sync/atomic"
	"testing"

	"go.laravel.com/laraveltest"
	"go.laravel.com/webtest"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/pin"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// reporterRequests are about one report, or about a comment of it.
var reporterRequests = map[string]struct {
	path string // with %v for the key
	send func(client *laraveltest.Client, address string) *webtest.Response
}{
	"open a report":             {reportsPath + "/%v", (*laraveltest.Client).GetJSON},
	"add a file to a report":    {reportsPath + "/%v/attachments", sendImage},
	"reply to a report":         {reportsPath + "/%v/replies", sendReply},
	"say that it is fixed":      {reportsPath + "/%v/answer", sendAnswer},
	"add an image to a comment": {commentsPath + "/%v/attachments", sendImage},
}

func sendReply(client *laraveltest.Client, address string) *webtest.Response {
	return client.PostJSON(address, map[string]any{"body": "Any news?"})
}

// sendAnswer is about a resolution of this moment.
func sendAnswer(client *laraveltest.Client, address string) *webtest.Response {
	return client.PostJSON(address, map[string]any{"fixed": true, "asked_at": client.Now()})
}

func sendImage(client *laraveltest.Client, address string) *webtest.Response {
	return client.WithHeader("Accept", "application/json").Upload(address, nil, screenshot("a.png"))
}

// pageOf is the query that a page carries which was made for the user.
func pageOf(t *testing.T, client *laraveltest.Client, user *testapp.User) string {
	t.Helper()
	query, err := pin.Query(client.Context(), user.AuthIdentifier())
	if err != nil {
		t.Fatal(err)
	}

	return "?" + query
}

func TestAReportIsForItsReporterAlone(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	client.Freeze()
	lena := testapp.CreateUser(t, client, testapp.User{})
	yara := testapp.CreateUser(t, client, testapp.User{Email: "yara@example.test"})
	omar := testapp.CreateUser(t, client, testapp.User{Email: "omar@example.test", IsDeveloper: true})
	testapp.CreateReport(t, client, yara, models.Report{})
	report := testapp.CreateReport(t, client, lena, models.Report{Status: models.StatusResolved, ResolvedAt: new(client.Now())})
	comment := testapp.CreateComment(t, client, lena, models.Comment{ReportID: report.ID})
	address := func(path string) string {
		if strings.HasPrefix(path, commentsPath) {
			return fmt.Sprintf(path, comment.ID)
		}

		return fmt.Sprintf(path, report.ID)
	}

	for name, request := range reporterRequests {
		t.Run(name, func(t *testing.T) {
			address := address(request.path)
			request.send(client, address).AssertUnauthorized().AssertHeader("Content-Type", "application/json")
			request.send(client.ActingAs(yara), address).AssertForbidden()
			request.send(client.ActingAs(omar), address).AssertForbidden()
			request.send(client.ActingAs(lena), address+pageOf(t, client, yara)).AssertUnauthorized()
		})
	}
	client.AssertDatabaseHas("feedback_items", map[string]any{"id": report.ID, "reporter_read_at": nil, "reporter_answer": nil})
	client.AssertDatabaseCount("feedback_comments", 1).AssertDatabaseEmpty("feedback_attachments").AssertDatabaseEmpty("feedback_activities")

	for name, request := range reporterRequests {
		t.Run(name, func(t *testing.T) {
			request.send(client.ActingAs(lena), address(request.path)+pageOf(t, client, lena)).AssertSuccessful()
		})
	}
}

func TestWhatIsNotThere(t *testing.T) {
	t.Parallel()
	var queries atomic.Int64
	client := testapp.New(t, counting(&queries))
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))

	for name, request := range reporterRequests {
		request.send(lena, fmt.Sprintf(request.path, math.MaxInt64)).AssertNotFound().AssertHeader("Content-Type", "application/json")

		before := queries.Load()
		for _, key := range []string{"abc", "9223372036854775808"} {
			request.send(lena, fmt.Sprintf(request.path, key)).AssertNotFound()
		}
		if asked := queries.Load() - before; asked != 0 {
			t.Errorf("%s: a key that no row can have took %d queries", name, asked)
		}
	}
}
