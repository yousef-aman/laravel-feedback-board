package handlers_test

import (
	"context"
	"fmt"
	"strings"
	"testing"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/cache"
	"go.laravel.com/eventtest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/webtest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

const developersPath = boardPath + "/api/v1/board"

// desk is an app with a reporter and two developers.
type desk struct {
	*laraveltest.Client
	t                *testing.T
	lena, omar, dana *testapp.User
}

func newDesk(t *testing.T, with ...laraveltest.Option) desk {
	t.Helper()

	return deskOf(t, testapp.New(t, with...))
}

func deskOf(t *testing.T, client *laraveltest.Client) desk {
	t.Helper()

	return desk{
		Client: client,
		t:      t,
		lena:   testapp.CreateUser(t, client, testapp.User{}),
		omar:   testapp.CreateUser(t, client, testapp.User{Name: "Omar", Email: "omar@example.test", IsDeveloper: true}),
		dana:   testapp.CreateUser(t, client, testapp.User{Name: "Dana", Email: "dana@example.test", IsDeveloper: true}),
	}
}

// withOutcomes is an app whose agents prepare replies.
func withOutcomes(change ...func(cfg *feedbackboard.Config)) laraveltest.Option {
	return testapp.Configure(func(cfg *feedbackboard.Config) {
		cfg.MCP.Enabled = true
		cfg.MCP.Outcomes = "send"
		for _, change := range change {
			change(cfg)
		}
	})
}

// busyReplies is a cache in which somebody else decides about every reply, and takes too long.
type busyReplies struct{ cache.Store }

func (s busyReplies) AcquireLock(ctx context.Context, name, owner string, ttl time.Duration) (bool, error) {
	if strings.Contains(name, "feedback-board:prepared:") {
		return false, &cache.LockTimeoutError{Name: name}
	}

	return s.Store.AcquireLock(ctx, name, owner, ttl)
}

var withBusyReplies = laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
	options.Cache = busyReplies{cache.NewMemoryStore()}
})

// report is one of Lena.
func (d desk) report(report models.Report) models.Report {
	d.t.Helper()

	return testapp.CreateReport(d.t, d.Client, d.lena, report)
}

func (d desk) comment(author *testapp.User, comment models.Comment) models.Comment {
	d.t.Helper()

	return testapp.CreateComment(d.t, d.Client, author, comment)
}

// prepared is a reply that an agent of Dana wrote.
func (d desk) prepared(reply models.PreparedReply) models.PreparedReply {
	d.t.Helper()

	return testapp.CreatePreparedReply(d.t, d.Client, d.dana, reply)
}

func developerPath(report models.Report) string {
	return fmt.Sprintf("%s/reports/%d", developersPath, report.ID)
}

// change sends the change as Omar does.
func (d desk) change(report models.Report, path string, body map[string]any) *webtest.Response {
	d.t.Helper()

	return d.ActingAs(d.omar).PostJSON(developerPath(report)+path, body)
}

// plan gives the report a label, a member and a checklist of its own.
func (d desk) plan(report models.Report, member *testapp.User) {
	d.t.Helper()
	label := models.Label{Name: "Phones", Color: models.ColorRed}
	list := models.Checklist{ReportID: report.ID, Title: "Now"}
	for _, err := range []error{
		model.Create(d.Context(), &label),
		model.AttachTo(d.Context(), &report, "labels", label.ID),
		model.Create(d.Context(), &models.Member{ReportID: report.ID, User: member.Ref()}),
		model.Create(d.Context(), &list),
		model.Create(d.Context(), &models.Task{ChecklistID: list.ID, Text: "Find it"}),
	} {
		if err != nil {
			d.t.Fatal(err)
		}
	}
}

// changed is the report after a change by Omar.
func (d desk) changed(report models.Report, path string, body map[string]any) developerReport {
	d.t.Helper()

	return developerReportOf(d.t, d.change(report, path, body).AssertSuccessful())
}

func (d desk) told() *eventtest.Fake {
	d.t.Helper()

	return eventtest.New(d.Client, eventtest.Only(events.StatusChanged{}, events.Replied{}))
}

type board struct {
	Reports []card
	Numbers numbers
}

// card has the fields that the tests look at. The recorded answers have them all.
type card struct {
	ID          int64
	Status      models.Status
	Assignee    *string
	Cover       *file
	Replies     int
	Internal    int
	Attachments int
	News        news
	Answer      *models.Answer
	Prepared    bool
	Labels      []int64
	DueOn       *string `json:"due_on"`
	Members     []string
	Tasks       *tasksDone
}

type tasksDone struct{ Done, Total int }

type news struct {
	New    bool
	Unread int
}

type numbers struct {
	Median    *int64
	Resolved  int
	ByAgent   *int `json:"by_agent"`
	Confirmed int
	NotYet    int `json:"not_yet"`
}

func boardOf(t *testing.T, answer *webtest.Response) board {
	t.Helper()
	var document struct{ Data board }
	decode(t, answer.Body, &document)

	return document.Data
}

func (d desk) board(developer *testapp.User) board {
	d.t.Helper()

	return boardOf(d.t, d.ActingAs(developer).GetJSON(developersPath).AssertOK())
}

// card is that of the report on the board of the developer.
func (d desk) card(developer *testapp.User, report models.Report) card {
	d.t.Helper()
	for _, card := range d.board(developer).Reports {
		if card.ID == report.ID {
			return card
		}
	}
	d.t.Fatalf("report %d isn't on the board", report.ID)

	return card{}
}

type developerReport struct {
	ID          int64
	Status      models.Status
	Priority    *models.Priority
	Reporter    *string
	Assignee    *string
	Answer      *models.Answer
	Cover       *file
	Attachments []file
	Context     []struct {
		Field, Value string
		Href         *string
	}
	PullRequest *string `json:"pull_request"`
	Feed        []entry
	Prepared    *waitingReply
	Labels      []int64
	DueOn       *string `json:"due_on"`
	Members     []member
	Checklists  []checklist
}

type member struct{ Key, Name string }

type checklist struct {
	ID    int64
	Title string
	Tasks []task
}

type task struct {
	ID   int64
	Text string
	Done bool
}

// entry is a comment or an activity.
type entry struct {
	Kind        string
	ID          int64
	Role        models.Role
	Name        *string
	Internal    bool
	Body        string
	Attachments []file
	WrittenBy   *writer `json:"written_by"`
	Action      string
	Actor       *string
	From, To    *string
	Assignee    *string
}

type waitingReply struct {
	State       models.ReplyState
	Outcome     models.Status
	Body        string
	ImageURL    *string `json:"image_url"`
	WrittenBy   writer  `json:"written_by"`
	ApprovedBy  *string `json:"approved_by"`
	Fingerprint string
}

type writer struct {
	Name *string
	Key  string
}

func developerReportOf(t *testing.T, answer *webtest.Response) developerReport {
	t.Helper()
	var document struct{ Data developerReport }
	decode(t, answer.Body, &document)

	return document.Data
}

func (d desk) open(developer *testapp.User, report models.Report) developerReport {
	d.t.Helper()

	return developerReportOf(d.t, d.ActingAs(developer).GetJSON(developerPath(report)).AssertOK())
}
