package contract_test

import (
	"fmt"
	"net/url"
	"testing"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/contract"
)

func boardReport(id int) string {
	return fmt.Sprintf("%s/board/reports/%d", api, id)
}

func TestTheBoard(t *testing.T) {
	scenario := contract.Start(t)

	scenario.AssertRecorded("board", scenario.As("omar").GetJSON(api+"/board").AssertOK().Body)
}

func TestAReportOnTheBoard(t *testing.T) {
	for name, id := range map[string]int{
		"confirmed": 3, "reopened": 4, "conversation": 5, "suggestion": 7, "asking": 8, "anonymous": 9, "waiting": 10,
	} {
		t.Run(name, func(t *testing.T) {
			scenario := contract.Start(t)

			res := scenario.As("omar").GetJSON(boardReport(id)).AssertOK()
			scenario.AssertRecorded("board-report-"+name, res.Body)
		})
	}
}

func TestChangingTheBoard(t *testing.T) {
	for recording, test := range map[string]struct {
		address string
		body    map[string]any
		status  int
	}{
		"board-moved":                 {api + "/board/moves", map[string]any{"report": 10, "status": "in_review", "shown": "new"}, 200},
		"board-refused-move":          {api + "/board/moves", map[string]any{"report": 4, "status": "closed", "shown": "resolved"}, 409},
		"board-report-status":         {boardReport(10) + "/status", map[string]any{"status": "in_progress", "shown": "new"}, 200},
		"board-report-refused-status": {boardReport(4) + "/status", map[string]any{"status": "closed", "shown": "resolved"}, 409},
		"board-report-priority":       {boardReport(10) + "/priority", map[string]any{"priority": "high"}, 200},
		"board-report-assignee":       {boardReport(10) + "/assignee", map[string]any{"assignee": "me"}, 200},
		"board-report-due":            {boardReport(10) + "/due", map[string]any{"due_on": "2026-06-30"}, 200},
		"board-report-label":          {boardReport(10) + "/labels", map[string]any{"label": 3, "on": true}, 200},
		"board-report-refused-label":  {boardReport(10) + "/labels", map[string]any{"label": 99, "on": true}, 409},
		"board-report-checklist":      {boardReport(10) + "/checklists", map[string]any{"title": "Answer"}, 201},
		"board-report-task":           {boardReport(5) + "/checklists/2/tasks", map[string]any{"text": "Tell Lena"}, 201},
		"board-report-task-done":      {boardReport(5) + "/tasks/3", map[string]any{"done": true}, 200},
		"board-report-task-moved":     {boardReport(5) + "/tasks/3/move", map[string]any{"checklist": 2, "above": nil, "below": 4}, 200},
		"board-label-created":         {api + "/board/labels", map[string]any{"name": "Speed", "color": "green"}, 201},
		"board-label-changed":         {api + "/board/labels/1", map[string]any{"name": "Checkout", "color": "orange"}, 200},
		"board-label-refused":         {api + "/board/labels/99", map[string]any{"name": "Checkout", "color": "orange"}, 409},
		"board-report-refused-reply":  {boardReport(7) + "/prepared/send", map[string]any{"fingerprint": "an older one"}, 409},
	} {
		t.Run(recording, func(t *testing.T) {
			scenario := contract.Start(t)

			res := scenario.As("omar").PostJSON(test.address, test.body).AssertStatus(test.status)
			scenario.AssertRecorded(recording, res.Body)
		})
	}
}

func TestTheTeam(t *testing.T) {
	scenario := contract.Start(t)
	omar := scenario.As("omar")

	scenario.AssertRecorded("board-team", omar.GetJSON(api+"/board/team").AssertOK().Body)

	res := omar.PostJSON(boardReport(5)+"/members", map[string]any{"member": scenario.Person("omar").Ref().Key(), "on": false}).AssertOK()
	scenario.AssertRecorded("board-report-member", res.Body)
}

func TestAPreparedReplyOnTheBoard(t *testing.T) {
	for recording, test := range map[string]struct {
		act  string
		body string
	}{
		"board-report-sent":      {act: "send"},
		"board-report-approved":  {act: "approve"},
		"board-report-edited":    {act: "edit", body: "شكرًا على الاقتراح. سنعود إليه لاحقًا."},
		"board-report-discarded": {act: "discard"},
	} {
		t.Run(recording, func(t *testing.T) {
			scenario := contract.Start(t)
			omar := scenario.As("omar")
			shown := omar.GetJSON(boardReport(7)).AssertOK().JSON[struct {
				Data struct {
					Prepared struct {
						Fingerprint string `json:"fingerprint"`
					} `json:"prepared"`
				} `json:"data"`
			}]().Data.Prepared.Fingerprint
			form := map[string]any{"fingerprint": shown}
			if test.body != "" {
				form["body"] = test.body
			}

			res := omar.PostJSON(boardReport(7)+"/prepared/"+test.act, form).AssertOK()
			scenario.AssertRecorded(recording, res.Body)
		})
	}
}

func TestAnsweringAReport(t *testing.T) {
	scenario := contract.Start(t)

	res := scenario.As("omar").WithHeader("Accept", "application/json").Upload(
		boardReport(10)+"/comments",
		url.Values{"body": {"Open your profile, then Addresses."}, "internal": {"0"}},
		pixel("addresses.png"),
	).AssertCreated()
	scenario.AssertRecorded("board-report-comment", res.Body)
}
