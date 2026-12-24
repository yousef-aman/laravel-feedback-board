package mcp_test

import (
	"encoding/json"
	"fmt"
	"os"
	"strings"
	"testing"

	sdk "github.com/modelcontextprotocol/go-sdk/mcp"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// wantedTools are the names, texts and schemas that agents get from every edition of the board.
func wantedTools(t *testing.T) []sdk.Tool {
	t.Helper()
	content, err := os.ReadFile("testdata/tools.json")
	if err != nil {
		t.Fatal(err)
	}
	var tools []sdk.Tool
	if err := json.Unmarshal(content, &tools); err != nil {
		t.Fatal(err)
	}

	return tools
}

func TestAnAgentSeesTheToolsOfItsLevel(t *testing.T) {
	t.Parallel()
	all := wantedTools(t)
	forNotes := all[:5]

	for _, test := range []struct {
		outcomes string
		level    models.Level
		want     []sdk.Tool
	}{
		{"off", models.LevelNotes, forNotes},
		{"off", models.LevelDrafts, forNotes},
		{"off", models.LevelSend, forNotes},
		{"drafts", models.LevelNotes, forNotes},
		{"drafts", models.LevelDrafts, all},
		{"drafts", models.LevelSend, all},
		{"send", models.LevelNotes, forNotes},
		{"send", models.LevelDrafts, all},
		{"send", models.LevelSend, all},
	} {
		t.Run(fmt.Sprintf("a key for %s where %s is the most", test.level, test.outcomes), func(t *testing.T) {
			t.Parallel()
			a := newAgent(t, test.level, withAgents(test.outcomes))

			assertEqual(t, a.ask[sdk.ListToolsResult]("tools/list", args{}).Tools, test.want)
		})
	}
}

func TestAToolOfAHigherLevelIsNotThere(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelNotes, withAgents("send")).through("claude-code", "2.1.353")
	report := a.report(models.Report{})
	reply := a.prepared(models.PreparedReply{ReportID: report.ID})

	for tool, arguments := range map[string]args{
		"finish_report":    {"id": report.ID, "reply": "Done.", "live": true},
		"release_reply":    {"id": report.ID},
		"set_priority":     {"id": report.ID, "priority": "urgent"},
		"attach_fix_image": {"id": report.ID},
	} {
		got := a.request("tools/call", a.params(tool, arguments)).JSON[struct {
			Error protocolError `json:"error"`
		}]().Error
		if want := (protocolError{Code: -32602, Message: "Tool [" + tool + "] not found."}); got != want {
			t.Errorf("%s gave %+v, want %+v", tool, got, want)
		}
	}
	a.AssertDatabaseCount("feedback_prepared_replies", 1)
	if stored := a.Find[models.PreparedReply](reply.ID); stored.Fingerprint() != reply.Fingerprint() || stored.UploadTokenHash != nil {
		t.Errorf("the reply is now %+v", stored)
	}
	if stored := a.Find[models.Report](report.ID); stored.Status != models.StatusNew || stored.Priority != nil {
		t.Errorf("the report is now %+v", stored)
	}
}

func TestAReportIsFoundByItsID(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelSend, withAgents("send"))
	report := a.report(models.Report{})

	a.says("get_report", args{"id": report.ID})
	a.says("get_report", args{"id": fmt.Sprint(report.ID)})
	for want, ids := range map[string][]any{
		"The id field is required.":        {nil},
		"The id field must be at least 1.": {0, -1},
		"The id field must be an integer.": {"abc", 1.5, []int{1}},
		"Report 999999 was not found.":     {999999},
	} {
		for _, id := range ids {
			for _, tool := range wantedTools(t)[1:] {
				a.assertRefused(want, tool.Name, args{"id": id})
			}
		}
	}
}

func TestAnErrorInAToolIsReportedAndNotShown(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelNotes, withAgents("off"))
	report := a.report(models.Report{})
	a.file(models.Attachment{ReportID: report.ID, MIME: new("image/png"), Path: "../secret.png"})

	res := a.request("tools/call", a.params("get_report_images", args{"id": report.ID}))

	if got := res.JSON[struct {
		Result sdk.CallToolResult `json:"result"`
	}]().Result; !got.IsError || textOf(got) != "The tool failed; the error was reported to the app." {
		t.Errorf("the answer was %s", res.Body)
	}
	if len(res.Reported) != 1 || strings.Contains(res.Body, "secret") {
		t.Errorf("reported %v and answered %s", res.Reported, res.Body)
	}
}
