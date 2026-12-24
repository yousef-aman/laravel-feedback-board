package mcp_test

import (
	"cmp"
	"encoding/json"
	"testing"
	"time"

	sdk "github.com/modelcontextprotocol/go-sdk/mcp"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/webtest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/agents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

const path = "/feedback-board/mcp"

var noon = time.Date(2026, 12, 24, 12, 0, 0, 0, time.UTC)

type args = map[string]any

// agent works with a key of Omar, a developer, on the reports of Lena. Its Client is the app without the key.
type agent struct {
	*laraveltest.Client
	t          testing.TB
	lena, omar *testapp.User
	key        *models.AgentKey
	connection *laraveltest.Client
	program    args
}

func withAgents(outcomes string, change ...func(cfg *feedbackboard.Config)) laraveltest.Option {
	return testapp.Configure(func(cfg *feedbackboard.Config) {
		cfg.MCP.Enabled, cfg.MCP.Outcomes = true, outcomes
		for _, change := range change {
			change(cfg)
		}
	})
}

func newAgent(t testing.TB, level models.Level, with ...laraveltest.Option) agent {
	t.Helper()
	client := testapp.New(t, with...)
	client.TravelTo(noon)
	client.Freeze()
	omar := createDeveloper(t, client)
	key, plain := issueKey(t, client, omar, level)

	return agent{
		Client:     client,
		t:          t,
		lena:       testapp.CreateUser(t, client, testapp.User{Name: "Lena", Email: "lena@example.test"}),
		omar:       omar,
		key:        key,
		connection: client.WithToken(plain),
	}
}

func createDeveloper(t testing.TB, client *laraveltest.Client) *testapp.User {
	t.Helper()

	return testapp.CreateUser(t, client, testapp.User{Name: "Omar", Email: "omar@example.test", IsDeveloper: true})
}

func issueKey(t testing.TB, client *laraveltest.Client, owner *testapp.User, level models.Level) (*models.AgentKey, string) {
	t.Helper()
	key, plain, err := agents.IssueKey(client.Context(), owner.Ref(), "laptop", level)
	if err != nil {
		t.Fatal(err)
	}

	return key, plain
}

func update[M any](t testing.TB, client *laraveltest.Client, m *M, values db.Values) {
	t.Helper()
	if err := model.Update(client.Context(), m, values); err != nil {
		t.Fatal(err)
	}
}

func remove[M any](t testing.TB, client *laraveltest.Client, m *M) {
	t.Helper()
	if err := model.Delete(client.Context(), m); err != nil {
		t.Fatal(err)
	}
}

// through is the same agent in a client that tells its name.
func (a agent) through(name, version string) agent {
	a.program = args{"name": name, "version": version}

	return a
}

func (a agent) report(report models.Report) models.Report {
	a.t.Helper()

	return testapp.CreateReport(a.t, a.Client, a.lena, report)
}

// prepared adds a reply that this agent wrote.
func (a agent) prepared(reply models.PreparedReply) models.PreparedReply {
	a.t.Helper()
	reply.AgentKeyID = &a.key.ID

	return testapp.CreatePreparedReply(a.t, a.Client, a.omar, reply)
}

func (a agent) approved(report models.Report, approver *testapp.User, via models.Via) models.PreparedReply {
	a.t.Helper()

	return a.prepared(models.PreparedReply{
		ReportID:    report.ID,
		State:       models.ReplyApproved,
		ApprovedBy:  approver.Ref(),
		ApprovedVia: &via,
		ApprovedAt:  &noon,
	})
}

func (a agent) comment(author *testapp.User, comment models.Comment) models.Comment {
	a.t.Helper()

	return testapp.CreateComment(a.t, a.Client, author, comment)
}

// file adds what the given file leaves out, but nothing to its disk.
func (a agent) file(file models.Attachment) models.Attachment {
	a.t.Helper()
	file.Disk = cmp.Or(file.Disk, "local")
	file.Path = cmp.Or(file.Path, "feedback-board/"+file.OriginalName)
	file.Size = cmp.Or(file.Size, 99)
	if file.MIME == nil {
		file.MIME = new("text/plain")
	}
	a.create(&file)

	return file
}

func (a agent) create[M any](m *M) {
	a.t.Helper()
	if err := model.Create(a.Context(), m); err != nil {
		a.t.Fatal(err)
	}
}

// request sends any method of the protocol.
func (a agent) request(method string, params args) *webtest.Response {
	a.t.Helper()

	return a.connection.PostJSON(path, args{"jsonrpc": "2.0", "id": 1, "method": method, "params": params}).AssertOK()
}

type protocolError struct {
	Code    int    `json:"code"`
	Message string `json:"message"`
}

// ask gives the result, or fails the test for an error of the protocol.
func (a agent) ask[R any](method string, params args) R {
	a.t.Helper()
	res := a.request(method, params)
	answer := res.JSON[struct {
		Result R              `json:"result"`
		Error  *protocolError `json:"error"`
	}]()
	if answer.Error != nil {
		a.t.Fatalf("%s gave the error %+v", method, *answer.Error)
	}

	return answer.Result
}

func (a agent) params(tool string, arguments args) args {
	params := args{"name": tool, "arguments": arguments}
	if a.program != nil {
		params["_meta"] = args{"io.modelcontextprotocol/clientInfo": a.program}
	}

	return params
}

func (a agent) call(tool string, arguments args) sdk.CallToolResult {
	a.t.Helper()

	return a.ask[sdk.CallToolResult]("tools/call", a.params(tool, arguments))
}

// says wants the tool to work, and gives its text.
func (a agent) says(tool string, arguments args) string {
	a.t.Helper()
	result := a.call(tool, arguments)
	if result.IsError {
		a.t.Fatalf("%s with %v gave the error %q", tool, arguments, textOf(result))
	}

	return textOf(result)
}

// refuses wants an error of the tool, and gives its text.
func (a agent) refuses(tool string, arguments args) string {
	a.t.Helper()
	result := a.call(tool, arguments)
	if !result.IsError {
		a.t.Fatalf("%s with %v gave no error, but %q", tool, arguments, textOf(result))
	}

	return textOf(result)
}

func (a agent) assertRefused(want, tool string, arguments args) {
	a.t.Helper()
	if got := a.refuses(tool, arguments); got != want {
		a.t.Errorf("%s with %v was refused with %q, want %q", tool, arguments, got, want)
	}
}

func textOf(result sdk.CallToolResult) string {
	return result.Content[0].(*sdk.TextContent).Text
}

func assertEqual(t testing.TB, got, want any) {
	t.Helper()
	if inJSON(t, got) != inJSON(t, want) {
		t.Errorf("got\n%s\nwant\n%s", inJSON(t, got), inJSON(t, want))
	}
}

func inJSON(t testing.TB, value any) string {
	t.Helper()
	text, err := json.MarshalIndent(value, "", "  ")
	if err != nil {
		t.Fatal(err)
	}

	return string(text)
}
