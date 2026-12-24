package commands_test

import (
	"context"
	"fmt"
	"os/exec"
	"strconv"
	"testing"
	"testing/synctest"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/cache"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/mailtest"
	"go.laravel.com/processtest"
	"go.laravel.com/schema"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

const isRepository = "git rev-parse --is-inside-work-tree"

func TestAReplyIsSentOnceItsFixIsLive(t *testing.T) {
	t.Parallel()
	inRepository := processtest.Result{Output: "true\n"}
	const (
		notLive    = "not live yet, the commit is not in the deployed code yet."
		cannotTell = "cannot tell, git cannot tell whether the commit is deployed."
	)

	for name, test := range map[string]struct {
		found, repository processtest.Answer
		flags             string
		want              string
		state             models.ReplyState
	}{
		"deployed":          {found: processtest.Result{}, want: "sent (the commit is in the deployed code).", state: models.ReplySent},
		"a dry run":         {found: processtest.Result{}, flags: " --dry-run --branch=main", want: "live, would send (the commit is in the deployed code).", state: models.ReplyApproved},
		"not deployed":      {found: processtest.Result{ExitCode: 1}, want: notLive, state: models.ReplyApproved},
		"an unknown commit": {found: processtest.Result{ExitCode: 128}, repository: inRepository, want: notLive, state: models.ReplyApproved},
		"no repository":     {found: processtest.Result{ExitCode: 128}, repository: processtest.Result{ExitCode: 128}, want: cannotTell, state: models.ReplyApproved},
		"a bare repository": {found: processtest.Result{ExitCode: 128}, repository: processtest.Result{Output: "false\n"}, want: cannotTell, state: models.ReplyApproved},
		"no git":            {found: processtest.FailedToStart(exec.ErrNotFound), want: cannotTell, state: models.ReplyApproved},
		"a slow git":        {found: processtest.TimedOut(processtest.Result{}), want: cannotTell, state: models.ReplyApproved},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			server := newServer(t, "drafts")
			reply := server.approved(server.omar, models.ViaBoard, models.PreparedReply{Body: "Fixed. Try again."})
			git := processtest.New(server.Client).Respond("git merge-base --is-ancestor "+commit+" HEAD", test.found)
			if test.repository != nil {
				git.Respond(isRepository, test.repository)
			}
			git.PreventStrayProcesses()
			sent := mailtest.New(server.Client)

			result := server.Command("feedback-board:release-replies" + test.flags).AssertSuccessful()

			if want := line(reply, test.want); result.Stdout != want {
				t.Errorf("the command says %q, want %q", result.Stdout, want)
			}
			server.assertState(reply, test.state)
			if test.state != models.ReplySent {
				server.AssertDatabaseEmpty("feedback_comments")
				if emails := sent.Emails(); len(emails) != 0 {
					t.Errorf("%d mails were sent", len(emails))
				}

				return
			}
			stored := server.Find[models.PreparedReply](reply.ID)
			if stored.SentVia == nil || *stored.SentVia != models.ViaCommand {
				t.Errorf("the reply was sent via %v", stored.SentVia)
			}
			comment := server.Find[models.Comment](*stored.CommentID)
			if comment.Author != server.omar.Ref() || comment.Body != "Fixed. Try again." {
				t.Errorf("%v wrote %q", comment.Author, comment.Body)
			}
			if status := server.Find[models.Report](reply.ReportID).Status; status != models.StatusResolved {
				t.Errorf("the report is %s", status)
			}
			if emails := sent.Emails(); len(emails) != 1 || !emails[0].HasTo(server.lena.Email) {
				t.Errorf("%d mails were sent, want one to the reporter", len(emails))
			}
		})
	}
}

func TestTheRepliesThatWaitForTheirFix(t *testing.T) {
	t.Parallel()
	for outcomes, byTerminal := range map[string]models.ReplyState{"drafts": models.ReplyApproved, "send": models.ReplySent} {
		t.Run(outcomes, func(t *testing.T) {
			t.Parallel()
			server := newServer(t, outcomes)
			git := processtest.New(server.Client)
			approvedThere := server.approved(server.omar, models.ViaTerminal, models.PreparedReply{})
			declined := server.approved(server.omar, models.ViaBoard, models.PreparedReply{Outcome: models.StatusDeclined})
			looksLikeAnOption := server.approved(server.omar, models.ViaBoard, models.PreparedReply{CommitSHA: new("--output=/tmp/x")})
			gone := server.approved(server.lena, models.ViaBoard, models.PreparedReply{})
			noCommit := server.approved(server.omar, models.ViaBoard, models.PreparedReply{})
			server.change("feedback_prepared_replies", noCommit.ID, db.Values{"commit_sha": nil})

			result := server.Command("feedback-board:release-replies").AssertSuccessful()

			want := line(looksLikeAnOption, "cannot tell, git cannot tell whether the commit is deployed.") +
				line(gone, "the approver is no longer a developer, so the reply went back to draft.") +
				line(noCommit, "cannot tell, no pull request or commit to check.")
			if byTerminal == models.ReplySent {
				want = line(approvedThere, "sent (the commit is in the deployed code).") + want
			}
			if result.Stdout != want {
				t.Errorf("the command says\n%s\nwant\n%s", result.Stdout, want)
			}
			server.assertState(approvedThere, byTerminal)
			server.assertState(declined, models.ReplyApproved)
			server.assertState(looksLikeAnOption, models.ReplyApproved)
			server.assertState(gone, models.ReplyDraft)
			server.assertState(noCommit, models.ReplyApproved)
			git.AssertNotRan("git merge-base --is-ancestor --output=/tmp/x HEAD")
		})
	}
}

func TestRepliesThatAreNamedNeedNoCheck(t *testing.T) {
	t.Parallel()
	server := newServer(t, "drafts")
	git := processtest.New(server.Client)
	ready := server.approved(server.omar, models.ViaBoard, models.PreparedReply{Outcome: models.StatusDeclined})
	byTerminal := server.approved(server.omar, models.ViaTerminal, models.PreparedReply{})
	gone := server.approved(server.lena, models.ViaBoard, models.PreparedReply{})
	closed := server.approved(server.omar, models.ViaBoard, models.PreparedReply{})
	draft := server.approved(server.omar, models.ViaBoard, models.PreparedReply{})
	server.change("feedback_prepared_replies", draft.ID, db.Values{"state": models.ReplyDraft})
	server.change("feedback_items", closed.ReportID, db.Values{"status": models.StatusClosed})
	without := models.PreparedReply{ReportID: server.report(models.Report{}).ID}
	id := func(reply models.PreparedReply) string { return strconv.FormatInt(reply.ReportID, 10) }

	server.Command("feedback-board:release-replies --dry-run " + id(ready)).AssertSuccessful().
		AssertOutputContains(line(ready, "live, would send (sent on request without the live check)."))
	server.assertState(ready, models.ReplyApproved)

	result := server.CommandArgs([]string{
		"feedback-board:release-replies",
		id(ready), id(byTerminal), id(gone), id(closed), id(draft), id(without), "999999", "12x", id(ready),
	}).AssertSuccessful()

	want := line(ready, "sent (sent on request without the live check).") +
		line(byTerminal, "waiting, a terminal approval is not sent at this ceiling.") +
		line(gone, "the approver is no longer a developer, so the reply went back to draft.") +
		line(closed, "the report is closed, so the reply was discarded.") +
		line(draft, "the reply is a draft; a person has to approve it first.") +
		line(without, "no prepared reply is waiting.") +
		"Report 999999: not found.\nReport 12x: not found.\n" +
		line(ready, "no prepared reply is waiting.")
	if result.Stdout != want {
		t.Errorf("the command says\n%s\nwant\n%s", result.Stdout, want)
	}
	server.assertState(ready, models.ReplySent)
	server.assertState(byTerminal, models.ReplyApproved)
	server.assertState(gone, models.ReplyDraft)
	server.assertState(closed, models.ReplyDiscarded)
	server.assertState(draft, models.ReplyDraft)
	git.AssertNothingRan()
}

func TestAReplyThatCannotBeSentStopsNoOther(t *testing.T) {
	// It waits for the lock, without real time.
	synctest.Test(t, func(t *testing.T) {
		var reported []error
		server := newServer(t, "drafts", laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
			options.Errors.Report = func(_ context.Context, err error) { reported = append(reported, err) }
		}))
		processtest.New(server.Client)
		busy := server.approved(server.omar, models.ViaBoard, models.PreparedReply{})
		next := server.approved(server.omar, models.ViaBoard, models.PreparedReply{})
		held, err := cache.Lock(fmt.Sprintf("feedback-board:prepared:%d", busy.ReportID), time.Hour).Acquire(server.Context())
		if !held || err != nil {
			t.Fatal("the lock is not free", err)
		}

		result := server.Command("feedback-board:release-replies").AssertSuccessful()

		want := line(busy, "failed to send. The log says why.") + line(next, "sent (the commit is in the deployed code).")
		if result.Stdout != want {
			t.Errorf("the command says\n%s\nwant\n%s", result.Stdout, want)
		}
		server.assertState(busy, models.ReplyApproved)
		if len(reported) != 1 {
			t.Errorf("reported %v, want one error for the busy reply", reported)
		}
	})
}

func TestRepliesThatCannotBeRead(t *testing.T) {
	t.Parallel()
	client := testapp.NewIsolated(t, testapp.Configure(func(cfg *feedbackboard.Config) { cfg.MCP.Enabled, cfg.MCP.Outcomes = true, "drafts" }))
	if err := schema.Drop(client.Context(), "feedback_prepared_replies"); err != nil {
		t.Fatal(err)
	}

	client.Command("feedback-board:release-replies").AssertExitCode(1)
}

func TestNothingIsSentWhileOutcomesAreOff(t *testing.T) {
	t.Parallel()
	server := newServer(t, "off")
	reply := server.approved(server.omar, models.ViaBoard, models.PreparedReply{})

	for _, arguments := range []string{"", " " + strconv.FormatInt(reply.ReportID, 10)} {
		server.Command("feedback-board:release-replies" + arguments).AssertSuccessful().
			AssertErrorOutputContains("Agent outcomes are off, so nothing was sent.")
	}

	server.assertState(reply, models.ReplyApproved)
}
