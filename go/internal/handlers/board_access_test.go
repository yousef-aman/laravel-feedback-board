package handlers_test

import (
	"fmt"
	"maps"
	"math"
	"net/http"
	"strings"
	"sync/atomic"
	"testing"

	"go.laravel.com/laraveltest"
	"go.laravel.com/webtest"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

type developerRequest struct {
	path   string         // with %v for the key of the report
	body   map[string]any // nil to read
	status int            // for a developer
}

var developerRequests = map[string]developerRequest{
	"see the board":   {path: "", status: http.StatusOK},
	"move a card":     {"/moves", map[string]any{"status": "in_progress", "shown": "new"}, http.StatusOK},
	"open a report":   {path: "/reports/%v", status: http.StatusOK},
	"change a status": {"/reports/%v/status", map[string]any{"status": "in_progress", "shown": "new"}, http.StatusOK},
	"set a priority":  {"/reports/%v/priority", map[string]any{"priority": "high"}, http.StatusOK},
	"take a report":   {"/reports/%v/assignee", map[string]any{"assignee": "me"}, http.StatusOK},
	"write a comment": {"/reports/%v/comments", map[string]any{"body": "Looking into it.", "internal": false}, http.StatusCreated},
	"send a reply":    {"/reports/%v/prepared/send", map[string]any{"fingerprint": "seen"}, http.StatusConflict},
	"approve a reply": {"/reports/%v/prepared/approve", map[string]any{"fingerprint": "seen"}, http.StatusConflict},
	"edit a reply":    {"/reports/%v/prepared/edit", map[string]any{"fingerprint": "seen", "body": "Fixed."}, http.StatusConflict},
	"discard a reply": {"/reports/%v/prepared/discard", map[string]any{"fingerprint": "seen"}, http.StatusConflict},

	"set a due date":     {"/reports/%v/due", map[string]any{"due_on": "2026-11-05"}, http.StatusOK},
	"put a label on":     {"/reports/%v/labels", map[string]any{"label": 9, "on": true}, http.StatusConflict},
	"add a member":       {"/reports/%v/members", map[string]any{"member": "nobody", "on": true}, http.StatusConflict},
	"add a checklist":    {"/reports/%v/checklists", map[string]any{"title": "Now"}, http.StatusCreated},
	"name a checklist":   {"/reports/%v/checklists/9", map[string]any{"title": "Now"}, http.StatusConflict},
	"delete a checklist": {"/reports/%v/checklists/9/delete", map[string]any{}, http.StatusOK},
	"add a task":         {"/reports/%v/checklists/9/tasks", map[string]any{"text": "Find it"}, http.StatusConflict},
	"change a task":      {"/reports/%v/tasks/9", map[string]any{"done": true}, http.StatusConflict},
	"move a task":        {"/reports/%v/tasks/9/move", map[string]any{"checklist": 9}, http.StatusConflict},
	"delete a task":      {"/reports/%v/tasks/9/delete", map[string]any{}, http.StatusOK},
}

// boardRequests are about the whole board.
var boardRequests = map[string]developerRequest{
	"see the team":   {path: "/team", status: http.StatusOK},
	"add a label":    {"/labels", map[string]any{"name": "Phones", "color": "red"}, http.StatusCreated},
	"change a label": {"/labels/9", map[string]any{"name": "Phones", "color": "red"}, http.StatusConflict},
	"delete a label": {"/labels/9/delete", map[string]any{}, http.StatusOK},
}

func allRequests() map[string]developerRequest {
	all := maps.Clone(developerRequests)
	maps.Copy(all, boardRequests)

	return all
}

func (r developerRequest) aboutReport() bool {
	return strings.Contains(r.path, "%v")
}

func (r developerRequest) send(client *laraveltest.Client, report any, query string) *webtest.Response {
	address := developersPath + strings.Replace(r.path, "%v", fmt.Sprint(report), 1) + query
	if r.body == nil {
		return client.GetJSON(address)
	}
	body := maps.Clone(r.body)
	if !r.aboutReport() {
		body["report"] = report
	}

	return client.PostJSON(address, body)
}

func TestTheBoardIsForDevelopersAlone(t *testing.T) {
	t.Parallel()
	desk := newDesk(t, withOutcomes())
	report := desk.report(models.Report{})

	for name, request := range allRequests() {
		t.Run(name, func(t *testing.T) {
			request.send(desk.Client, report.ID, "").AssertUnauthorized().AssertExactJSON(map[string]any{"message": "Unauthenticated."})
			refused := request.send(desk.ActingAs(desk.lena), report.ID, "").AssertForbidden().
				AssertHeader("Cache-Control", "no-store, private").AssertJSONMissingPath("data")
			// Nobody else learns which reports there are.
			if missing := request.send(desk.ActingAs(desk.lena), math.MaxInt64, "").AssertForbidden(); missing.Body != refused.Body {
				t.Errorf("a missing report is refused with %s, and one that is there with %s", missing.Body, refused.Body)
			}
			request.send(desk.ActingAs(desk.dana), report.ID, pageOf(t, desk.Client, desk.omar)).AssertUnauthorized()
		})
	}

	desk.AssertDatabaseHas("feedback_items", map[string]any{"id": report.ID, "status": "new", "priority": nil, "assignee_id": nil, "due_on": nil})
	for _, table := range []string{"feedback_comments", "feedback_activities", "feedback_reads", "feedback_labels", "feedback_checklists"} {
		desk.AssertDatabaseEmpty(table)
	}
}

func TestADeveloperMaySendEveryRequest(t *testing.T) {
	t.Parallel()
	desk := newDesk(t, withOutcomes())

	for name, request := range allRequests() {
		t.Run(name, func(t *testing.T) {
			report := desk.report(models.Report{})
			request.send(desk.ActingAs(desk.omar), report.ID, pageOf(t, desk.Client, desk.omar)).
				AssertStatus(request.status).AssertHeader("Cache-Control", "no-store, private").AssertJSONPathWhere("data", func(document any) bool { return document != nil })
		})
	}
}

func TestSomeoneWhoIsNoDeveloperAnyMore(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})
	desk.open(desk.omar, report)

	desk.omar.IsDeveloper = false
	for name, request := range allRequests() {
		t.Run(name, func(t *testing.T) {
			request.send(desk.ActingAs(desk.omar), report.ID, "").AssertForbidden()
		})
	}
}

func TestAReportThatIsNotOnTheBoard(t *testing.T) {
	t.Parallel()
	var queries atomic.Int64
	desk := newDesk(t, withOutcomes(), counting(&queries))
	omar := desk.ActingAs(desk.omar)

	for name, request := range developerRequests {
		if request.path == "" {
			continue
		}
		request.send(omar, math.MaxInt64, "").AssertNotFound().AssertHeader("Content-Type", "application/json")
		if !request.aboutReport() {
			continue
		}
		before := queries.Load()
		for _, key := range []string{"latest", "9223372036854775808"} {
			request.send(omar, key, "").AssertNotFound()
		}
		if asked := queries.Load() - before; asked != 0 {
			t.Errorf("%s: a key that no report can have took %d queries", name, asked)
		}
	}
	desk.AssertDatabaseEmpty("feedback_reads")
}
