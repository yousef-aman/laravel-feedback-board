package contract_test

import (
	"encoding/base64"
	"fmt"
	"net/http"
	"net/url"
	"testing"

	"go.laravel.com/laraveltest"
	"go.laravel.com/webtest"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/contract"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

const (
	board = "https://app.test/feedback-board"
	api   = board + "/api/v1"
)

func TestConfigOfAReporter(t *testing.T) {
	scenario := contract.Start(t)

	scenario.AssertRecorded("config-form", scenario.As("lena").GetJSON(api+"/config?lang=en").AssertOK().Body)
}

func TestConfigOfAFormerReporter(t *testing.T) {
	scenario := contract.Start(t)
	scenario.Person("lena").CannotReport = true

	scenario.AssertRecorded("config-reports", scenario.As("lena").GetJSON(api+"/config?lang=en").AssertOK().Body)
}

func TestTheScreensOfThePages(t *testing.T) {
	scenario := contract.Start(t)

	reports := scenario.As("lena").Get(board + "/feedback").AssertOK()
	scenario.AssertRecorded("reports-screen", testapp.Document(t, reports))
	kanban := scenario.As("omar").Get(board + "/feedback/board").AssertOK()
	scenario.AssertRecorded("board-screen", testapp.Document(t, kanban))
}

func TestTheListOfAReporter(t *testing.T) {
	scenario := contract.Start(t)

	scenario.AssertRecorded("reports", scenario.As("lena").GetJSON(api+"/reports").AssertOK().Body)
}

func TestAReportAsItsReporterReadsIt(t *testing.T) {
	for name, test := range map[string]struct {
		report int
		reader string
	}{
		"closed":       {1, "lena"},
		"declined":     {2, "lena"},
		"confirmed":    {3, "lena"},
		"reopened":     {4, "lena"},
		"conversation": {5, "lena"},
		"own":          {6, "omar"},
		"suggestion":   {7, "yara"},
		"asking":       {8, "lena"},
		"waiting":      {10, "lena"},
	} {
		t.Run(name, func(t *testing.T) {
			scenario := contract.Start(t)

			res := scenario.As(test.reader).GetJSON(fmt.Sprintf("%s/reports/%d", api, test.report)).AssertOK()
			scenario.AssertRecorded("report-"+name, res.Body)
		})
	}
}

func TestSendingAReport(t *testing.T) {
	scenario := contract.Start(t)
	lena := scenario.As("lena")
	form := lena.GetJSON(api + "/config?lang=en").AssertOK().JSON[struct {
		Data struct {
			URLs struct {
				Reports string `json:"reports"`
			} `json:"urls"`
		} `json:"data"`
	}]()

	sent := lena.PostJSON(form.Data.URLs.Reports, map[string]any{
		"type":        "bug",
		"title":       "The search finds nothing",
		"description": "Not even my own name.",
	}).AssertCreated()
	scenario.AssertRecorded("report-created", sent.Body)

	added := upload(lena, testapp.FilesURL(sent), "search.png").AssertCreated()
	scenario.AssertRecorded("report-attachment", added.Body)
}

func TestSendingAFileTooLate(t *testing.T) {
	scenario := contract.Start(t)

	late := upload(scenario.As("lena"), api+"/reports/10/attachments", "late.png").AssertConflict()
	scenario.AssertRecorded("report-refused-attachment", late.Body)
}

func TestAReply(t *testing.T) {
	scenario := contract.Start(t)
	fields := url.Values{"body": {`I found it: under "Addresses".`}}

	sent := scenario.As("lena").WithHeader("Accept", "application/json").
		Upload(api+"/reports/10/replies", fields, pixel("addresses.png")).AssertCreated()
	scenario.AssertRecorded("report-reply", sent.Body)
}

func TestAnsweringWhetherTheProblemIsFixed(t *testing.T) {
	for name, test := range map[string]struct {
		answer map[string]any
		status int
	}{
		"report-answered-yes":   {map[string]any{"fixed": true, "asked_at": "2026-06-13T15:00:00+00:00"}, http.StatusOK},
		"report-answered-no":    {map[string]any{"fixed": false, "asked_at": "2026-06-13T15:00:00+00:00", "note": "It works on my computer, not on my phone."}, http.StatusOK},
		"report-refused-answer": {map[string]any{"fixed": true, "asked_at": "2026-06-12T18:00:00+00:00"}, http.StatusConflict},
	} {
		t.Run(name, func(t *testing.T) {
			scenario := contract.Start(t)

			res := scenario.As("lena").PostJSON(api+"/reports/8/answer", test.answer).AssertStatus(test.status)
			scenario.AssertRecorded(name, res.Body)
		})
	}
}

func TestAddingAnImageToAComment(t *testing.T) {
	scenario := contract.Start(t)
	lena := scenario.As("lena")
	reply := lena.PostJSON(api+"/reports/10/replies", map[string]any{"body": "Here it is."}).AssertCreated().JSON[struct {
		Data struct {
			CommentID int64 `json:"comment_id"`
		} `json:"data"`
	}]()

	address := fmt.Sprintf("%s/comments/%d/attachments", api, reply.Data.CommentID)
	added := lena.WithHeader("Accept", "application/json").Upload(address, url.Values{"key": {"menu20260615"}}, pixel("menu.png")).AssertCreated()
	scenario.AssertRecorded("comment-attachment", added.Body)
}

func TestEditingAText(t *testing.T) {
	for name, test := range map[string]struct {
		author string
		text   string
		edit   map[string]any
		status int
	}{
		"report-edited": {"yara", "/reports/7", map[string]any{
			"title":       "التقويم الهجري في الفواتير",
			"description": "نحتاج التاريخ **الهجري** بجانب الميلادي.",
			"format":      "markdown",
			"edited_at":   "2026-06-11T06:45:00+00:00",
		}, http.StatusOK},
		"report-refused-edit": {"lena", "/reports/1", map[string]any{
			"title": "The footer says 2025", "description": nil, "format": "plain", "edited_at": nil,
		}, http.StatusConflict},
		"comment-edited": {"lena", "/comments/13", map[string]any{
			"body": "Still nothing. I looked in *spam* too.", "format": "markdown", "edited_at": "2026-06-14T08:05:00+00:00",
		}, http.StatusOK},
		"comment-refused-edit": {"lena", "/comments/13", map[string]any{
			"body": "It came!", "format": "plain", "edited_at": nil,
		}, http.StatusConflict},
	} {
		t.Run(name, func(t *testing.T) {
			scenario := contract.Start(t)

			res := scenario.As(test.author).PostJSON(api+test.text+"/edit", test.edit).AssertStatus(test.status)
			scenario.AssertRecorded(name, res.Body)
		})
	}
}

func TestAddingAnImageToACommentTooLate(t *testing.T) {
	scenario := contract.Start(t)

	late := upload(scenario.As("lena"), api+"/comments/13/attachments", "late.png").AssertConflict()
	scenario.AssertRecorded("comment-refused-attachment", late.Body)
}

func upload(client *laraveltest.Client, address, name string) *webtest.Response {
	return client.WithHeader("Accept", "application/json").Upload(address, nil, pixel(name))
}

// pixel is the picture of the recordings, in 70 bytes.
func pixel(name string) webtest.File {
	content, err := base64.StdEncoding.DecodeString("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==")
	if err != nil {
		panic(err)
	}

	return webtest.File{Field: "file", Name: name, Content: content}
}
