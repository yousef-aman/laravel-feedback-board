package handlers_test

import (
	"net/http"
	"testing"

	"go.laravel.com/laraveltest"
	"go.laravel.com/webtest"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func TestNoAnswerIsStored(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	yara := testapp.CreateUser(t, client, testapp.User{Email: "yara@example.test"})
	report := resolved(t, client, lena)
	reply := func(client *laraveltest.Client, body string) *webtest.Response {
		return client.PostJSON(repliesPath(report), map[string]any{"body": body})
	}
	as := client.ActingAs(lena)

	for name, test := range map[string]struct {
		status int
		answer *webtest.Response
	}{
		"a list":              {http.StatusOK, as.GetJSON(reportsPath)},
		"a new reply":         {http.StatusCreated, reply(as, "Any news?")},
		"unreadable JSON":     {http.StatusBadRequest, as.PostBody(repliesPath(report), "application/json", []byte(`{"body":`))},
		"a guest":             {http.StatusUnauthorized, client.GetJSON(reportsPath)},
		"someone else":        {http.StatusForbidden, client.ActingAs(yara).GetJSON(reportPath(report))},
		"a wrong token":       {http.StatusForbidden, reply(as.WithHeader("Sec-Fetch-Site", "cross-site"), "Any news?")},
		"no such report":      {http.StatusNotFound, as.GetJSON(reportsPath + "/999999")},
		"no such route":       {http.StatusNotFound, as.GetJSON(reportsPath + "/1/nothing")},
		"another method":      {http.StatusMethodNotAllowed, as.DeleteJSON(reportsPath)},
		"a late answer":       {http.StatusConflict, answer(as, report, map[string]any{"fixed": true, "asked_at": "2020-01-01T00:00:00Z"})},
		"an empty reply":      {http.StatusUnprocessableEntity, reply(as, "")},
		"one reply too many":  {http.StatusTooManyRequests, tooMany(func() *webtest.Response { return reply(client.ActingAs(yara), "") })},
		"a file that is late": {http.StatusConflict, upload(as, report, screenshot("a.png"))},
	} {
		if test.answer.Status != test.status {
			t.Errorf("%s got %d, want %d", name, test.answer.Status, test.status)
		}
		if got := test.answer.Header.Get("Cache-Control"); got != "no-store, private" {
			t.Errorf("%s was sent with Cache-Control: %s", name, got)
		}
	}
}

// tooMany gives the first answer after those that the limit lets through.
func tooMany(ask func() *webtest.Response) *webtest.Response {
	for range 20 {
		ask()
	}

	return ask()
}
