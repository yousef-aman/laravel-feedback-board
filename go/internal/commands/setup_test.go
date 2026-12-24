package commands_test

import (
	"fmt"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/laraveltest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// server is where the commands run.
type server struct {
	*laraveltest.Client
	t          testing.TB
	lena, omar *testapp.User
}

func withAgents(outcomes string) laraveltest.Option {
	return testapp.Configure(func(cfg *feedbackboard.Config) {
		cfg.MCP.Enabled, cfg.MCP.Outcomes = true, outcomes
	})
}

// newServer lets agents do as much as the level says.
func newServer(t testing.TB, outcomes string, with ...laraveltest.Option) server {
	t.Helper()
	client := testapp.New(t, append(with, withAgents(outcomes))...)

	return server{
		Client: client,
		t:      t,
		lena:   testapp.CreateUser(t, client, testapp.User{}),
		omar:   testapp.CreateUser(t, client, testapp.User{Name: "Omar", Email: "omar@example.test", IsDeveloper: true}),
	}
}

func (s server) report(report models.Report) models.Report {
	s.t.Helper()

	return testapp.CreateReport(s.t, s.Client, s.lena, report)
}

const commit = "0123456789abcdef0123456789abcdef01234567"

// approved adds a reply that the person approved, on a report of its own.
func (s server) approved(by *testapp.User, via models.Via, reply models.PreparedReply) models.PreparedReply {
	s.t.Helper()
	reply.ReportID = s.report(models.Report{}).ID
	reply.State, reply.ApprovedBy, reply.ApprovedVia = models.ReplyApproved, by.Ref(), &via
	if reply.CommitSHA == nil {
		reply.CommitSHA = new(commit)
	}

	return testapp.CreatePreparedReply(s.t, s.Client, s.omar, reply)
}

func (s server) change(table string, id int64, values db.Values) {
	s.t.Helper()
	if _, err := db.Table(table).WhereEq("id", id).Update(s.Context(), values); err != nil {
		s.t.Fatal(err)
	}
}

func (s server) assertState(reply models.PreparedReply, want models.ReplyState) {
	s.t.Helper()
	if got := s.Find[models.PreparedReply](reply.ID).State; got != want {
		s.t.Errorf("the reply of report %d is %s, want %s", reply.ReportID, got, want)
	}
}

func line(reply models.PreparedReply, answer string) string {
	return fmt.Sprintf("Report %d: %s\n", reply.ReportID, answer)
}
