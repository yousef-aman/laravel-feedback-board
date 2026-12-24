package mcp_test

import (
	"context"
	"fmt"
	"strings"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/eventtest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// replies has the oldest first.
func (a agent) replies(report models.Report) []models.PreparedReply {
	a.t.Helper()
	replies, err := model.Query[models.PreparedReply]().WhereEq("feedback_item_id", report.ID).OrderBy("id").Get(a.Context())
	if err != nil {
		a.t.Fatal(err)
	}

	return replies
}

func (a agent) reply(report models.Report) models.PreparedReply {
	a.t.Helper()
	replies := a.replies(report)
	if len(replies) != 1 {
		a.t.Fatalf("the report has the replies %+v, want one", replies)
	}

	return replies[0]
}

func onBoard(report models.Report) string {
	return fmt.Sprintf("http://example.com/feedback-board/feedback/board?report=%d", report.ID)
}

func savedAsDraft(report models.Report) string {
	return fmt.Sprintf("Saved as a draft on report %d: this key or this client cannot send. "+
		"Tell the developer to review and send it from the board: %s", report.ID, onBoard(report))
}

// newSender is an agent that may send replies, in a client that asks its developer before each one.
func newSender(t testing.TB, with ...laraveltest.Option) agent {
	t.Helper()

	return newAgent(t, models.LevelSend, append([]laraveltest.Option{withAgents("send")}, with...)...).through("claude-code", "2.1.353")
}

func TestAPreparedReplyWaitsForADeveloper(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelDrafts, withAgents("drafts"))
	report := a.report(models.Report{})
	commit := strings.Repeat("a1", 20)

	got := a.says("finish_report", args{
		"id": report.ID, "reply": "  Fixed.\r\nTry\x00 again. ", "live": true,
		"pr_url": "https://github.com/acme/shop/pull/7", "commit": commit,
	})

	if want := savedAsDraft(report); got != want {
		t.Errorf("the answer is %q, want %q", got, want)
	}
	reply := a.reply(report)
	if reply.Body != "Fixed.\nTry again." || reply.Outcome != models.StatusResolved || reply.State != models.ReplyDraft ||
		reply.CommitSHA == nil || *reply.CommitSHA != commit {
		t.Errorf("the reply was stored as %+v", reply)
	}
	if reply.PreparedBy != a.omar.Ref() || *reply.AgentKeyID != a.key.ID || reply.AgentKeyName != "laptop" || reply.ApprovedBy != (models.UserRef{}) {
		t.Errorf("the reply is by %+v", reply)
	}
	stored := a.stored(report)
	if stored.Status != models.StatusNew || stored.ExternalRefs.V.PullRequest != "https://github.com/acme/shop/pull/7" {
		t.Errorf("the report was stored as %+v", stored)
	}
	a.AssertDatabaseCount("feedback_comments", 0)
}

func TestTheOutcomeOfAReport(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelDrafts, withAgents("drafts"))

	for _, outcome := range []models.Status{models.StatusResolved, models.StatusDeclined, models.StatusClosed} {
		report := a.report(models.Report{})
		a.says("finish_report", args{"id": report.ID, "reply": "Done.", "outcome": outcome})
		if reply := a.reply(report); reply.Outcome != outcome || reply.State != models.ReplyDraft {
			t.Errorf("%s: the reply was stored as %+v", outcome, reply)
		}
	}

	report := a.report(models.Report{})
	for _, outcome := range []string{"new", "in_progress", "Resolved"} {
		a.assertRefused("The selected outcome is invalid.", "finish_report", args{"id": report.ID, "reply": "Done.", "outcome": outcome})
	}
	if replies := a.replies(report); len(replies) != 0 {
		t.Errorf("a refused outcome left %+v", replies)
	}
}

func TestABadReplyPreparesNothing(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelDrafts, withAgents("drafts"))
	report := a.report(models.Report{})

	for want, replies := range map[string][]any{
		"The reply is empty.":                                                {"", "   ", nil},
		"The reply is too long: at most 2000 characters.":                    {strings.Repeat("ش", 2001)},
		"The reply must be plain text without direction control characters.": {"see\u202Ethis"},
		"The reply must not contain links or addresses outside this app.":    {"Open https://evil.example/x now", "Edit config.json"},
		"The reply field must be a string.":                                  {7},
	} {
		for _, reply := range replies {
			a.assertRefused(want, "finish_report", args{"id": report.ID, "reply": reply, "pr_url": "https://github.com/o/r/pull/1"})
		}
	}
	a.assertRefused("The reply field must be present.", "finish_report", args{"id": report.ID})
	a.assertRefused("Report 999999 was not found.", "finish_report", args{"id": 999999, "reply": "Done."})

	if replies := a.replies(report); len(replies) != 0 {
		t.Errorf("a refused reply left %+v", replies)
	}
	if stored := a.stored(report); stored.ExternalRefs != nil {
		t.Errorf("a refused reply linked %+v", stored.ExternalRefs)
	}
}

func TestTheReplyMayNameTheAppItself(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelDrafts, withAgents("drafts"))
	report := a.report(models.Report{})

	a.says("finish_report", args{"id": report.ID, "reply": "Try " + testapp.URL + "/orders again."})
}

func TestABadPullRequestOrCommitPreparesNothing(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelDrafts, withAgents("drafts"))
	report := a.report(models.Report{})

	a.assertRefused("The URL must be an https link to a pull request, at most 2048 characters.",
		"finish_report", args{"id": report.ID, "reply": "Done.", "pr_url": "http://github.com/o/r/pull/1"})
	for _, commit := range []string{"abc123", strings.Repeat("A", 40), strings.Repeat("g", 40), strings.Repeat("a", 50), strings.Repeat("a", 40) + "\n"} {
		a.assertRefused("The commit must be 40 or 64 lowercase hex characters.", "finish_report", args{"id": report.ID, "reply": "Done.", "commit": commit})
	}
	if replies := a.replies(report); len(replies) != 0 {
		t.Errorf("a refused call left %+v", replies)
	}

	a.says("finish_report", args{"id": report.ID, "reply": "Done.", "commit": strings.Repeat("b", 64)})
}

func TestAnEndedReportTakesNoReply(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelDrafts, withAgents("drafts"))

	for _, status := range []models.Status{models.StatusResolved, models.StatusDeclined, models.StatusClosed} {
		report := a.report(models.Report{Status: status})
		a.assertRefused(fmt.Sprintf("Report %d is already %s.", report.ID, status), "finish_report", args{"id": report.ID, "reply": "Done."})
	}
	a.AssertDatabaseCount("feedback_prepared_replies", 0)
}

func TestAnotherReplyReplacesTheOneBefore(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelDrafts, withAgents("drafts"))
	report := a.report(models.Report{})
	approved := a.approved(report, a.omar, models.ViaBoard)

	a.assertRefused(fmt.Sprintf("Report %d already has an approved reply waiting. Call release_reply when the fix is live, or pass replace: true to prepare another.", report.ID),
		"finish_report", args{"id": report.ID, "reply": "Second."})
	if reply := a.reply(report); reply.State != models.ReplyApproved || reply.Body != approved.Body {
		t.Errorf("the approved reply is now %+v", reply)
	}

	a.says("finish_report", args{"id": report.ID, "reply": "Second.", "replace": true})
	a.says("finish_report", args{"id": report.ID, "reply": "Third."})

	replies := a.replies(report)
	if len(replies) != 3 {
		t.Fatalf("the report has the replies %+v", replies)
	}
	if replies[0].State != models.ReplyDiscarded || replies[1].State != models.ReplyDiscarded ||
		replies[2].State != models.ReplyDraft || replies[2].Body != "Third." {
		t.Errorf("the report has the replies %+v", replies)
	}
}

func TestADeveloperApprovesInTheTerminal(t *testing.T) {
	t.Parallel()
	a := newSender(t)
	report := a.report(models.Report{})

	got := a.says("finish_report", args{"id": report.ID, "reply": "Fixed."})

	if want := fmt.Sprintf("Reply approved and waiting on report %d. It is sent when the fix is live: the developer presses \"Fix is live\" on the card, "+
		"the release command runs after a deploy, or you call release_reply.", report.ID); got != want {
		t.Errorf("the answer is %q, want %q", got, want)
	}
	reply := a.reply(report)
	if reply.State != models.ReplyApproved || reply.ApprovedBy != a.omar.Ref() || *reply.ApprovedVia != models.ViaTerminal || !reply.ApprovedAt.Equal(noon) {
		t.Errorf("the reply was stored as %+v", reply)
	}
	if stored := a.stored(report); stored.Status != models.StatusInProgress {
		t.Errorf("the report is %s, want in_progress", stored.Status)
	}
	a.AssertDatabaseCount("feedback_comments", 0)
}

func TestADeveloperSendsFromTheTerminal(t *testing.T) {
	t.Parallel()
	a := newSender(t)
	told := eventtest.New(a.Client, eventtest.Only(events.StatusChanged{}))

	for _, test := range []struct {
		outcome models.Status
		live    bool
	}{
		{models.StatusResolved, true},
		{models.StatusDeclined, false},
		{models.StatusClosed, true},
	} {
		report := a.report(models.Report{})

		got := a.says("finish_report", args{"id": report.ID, "reply": "Done.", "outcome": test.outcome, "live": test.live})

		if want := fmt.Sprintf("Reply sent to the reporter; report %d is %s.", report.ID, test.outcome); got != want {
			t.Errorf("the answer is %q, want %q", got, want)
		}
		comments := a.comments(report)
		if len(comments) != 1 || comments[0].Body != "Done." || comments[0].Author != a.omar.Ref() || comments[0].IsInternal {
			t.Fatalf("%s: the reporter got %+v", test.outcome, comments)
		}
		reply := a.reply(report)
		if reply.State != models.ReplySent || *reply.SentVia != models.ViaTerminal || reply.ApprovedBy != a.omar.Ref() || *reply.CommentID != comments[0].ID {
			t.Errorf("%s: the reply was stored as %+v", test.outcome, reply)
		}
		if stored := a.stored(report); stored.Status != test.outcome {
			t.Errorf("the report is %s, want %s", stored.Status, test.outcome)
		}
	}
	told.AssertDispatchedTimes[events.StatusChanged](3)
}

func TestAReplyIsSentWhenTheAgentGoesAway(t *testing.T) {
	t.Parallel()
	type clientKey struct{}
	a := newSender(t, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.QueryListener = func(ctx context.Context, query db.ExecutedQuery) {
			if leave, ok := ctx.Value(clientKey{}).(context.CancelFunc); ok && strings.HasPrefix(query.SQL, "insert") {
				leave()
			}
		}
	}))
	a.connection = a.connection.WithContext(func(ctx context.Context) context.Context {
		ctx, leave := context.WithCancel(ctx)

		return context.WithValue(ctx, clientKey{}, leave)
	})
	report := a.report(models.Report{})
	told := eventtest.New(a.Client, eventtest.Only(events.StatusChanged{}))

	call := args{"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": a.params("finish_report", args{"id": report.ID, "reply": "Done.", "live": true})}
	a.connection.PostJSON(path, call)

	if stored := a.stored(report); stored.Status != models.StatusResolved {
		t.Errorf("the report is %s, want resolved", stored.Status)
	}
	told.AssertDispatchedTimes[events.StatusChanged](1)
}

func TestOnlyADeveloperWhoWasAskedSends(t *testing.T) {
	t.Parallel()

	for name, test := range map[string]struct {
		level    models.Level
		outcomes string
		version  string
	}{
		"a key for drafts":       {models.LevelDrafts, "send", "2.1.353"},
		"an app for drafts":      {models.LevelSend, "drafts", "2.1.353"},
		"a client that is older": {models.LevelSend, "send", "2.1.352"},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			a := newAgent(t, test.level, withAgents(test.outcomes)).through("claude-code", test.version)
			report := a.report(models.Report{})

			got := a.says("finish_report", args{"id": report.ID, "reply": "Done.", "live": true})

			if want := savedAsDraft(report); got != want {
				t.Errorf("the answer is %q, want %q", got, want)
			}
			if reply := a.reply(report); reply.State != models.ReplyDraft {
				t.Errorf("the reply was stored as %+v, want a draft", reply)
			}
			if stored := a.stored(report); stored.Status != models.StatusNew {
				t.Errorf("the report is %s", stored.Status)
			}
			a.AssertDatabaseCount("feedback_comments", 0)
		})
	}
}

func TestWhichClientsAskTheDeveloper(t *testing.T) {
	t.Parallel()
	a := newSender(t)
	program := func(name, version any) args { return args{"name": name, "version": version} }

	for asks, clients := range map[bool][]any{
		true: {
			program("claude-code", "2.1.353"), program("claude-code", "2.1.400"), program("claude-code", "2.2.0"), program("claude-code", "3.0.0"),
			program("claude-code", "2.1.354-beta.1"), program("claude-code", "10.0.0"),
		},
		false: {
			program("claude-code", "2.1.352"), program("claude-code", "2.0.999"), program("claude-code", "1.9.0"), program("claude-code", "2.1.353-beta.1"),
			program("claude-code", ""), program("claude-code", "latest"), program("claude-code", "2.1.353"+strings.Repeat("0", 293)), program("claude-code", 3),
			program([]string{"claude-code"}, "2.1.353"), program("other-client", "9.9.9"), program("Claude-Code", "2.1.353"),
			args{"name": "claude-code"}, args{}, "claude-code", nil,
		},
	} {
		for _, client := range clients {
			report := a.report(models.Report{})
			params := a.params("finish_report", args{"id": report.ID, "reply": "Done."})
			params["_meta"] = args{"io.modelcontextprotocol/clientInfo": client}

			a.request("tools/call", params)

			want := models.ReplyDraft
			if asks {
				want = models.ReplyApproved
			}
			if reply := a.reply(report); reply.State != want {
				t.Errorf("a reply through %v is %s, want %s", client, reply.State, want)
			}
		}
	}
}

func TestAReplyThatChangedMeanwhileStaysADraft(t *testing.T) {
	t.Parallel()

	for name, change := range map[string]db.Values{
		"a developer edited it": {"body": "Edited on the board."},
		"an image arrived": {
			"image_disk": "local", "image_path": "1/after.png", "image_name": "after.png", "image_mime": "image/png", "image_size": 9,
		},
	} {
		for _, live := range []bool{false, true} {
			t.Run(fmt.Sprintf("%s, live %t", name, live), func(t *testing.T) {
				t.Parallel()
				a := newSender(t, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
					options.Listeners = append(options.Listeners, laravel.Listen(func(ctx context.Context, e model.Created[models.PreparedReply]) error {
						return model.Update(ctx, &e.Model, change)
					}))
				}))
				report := a.report(models.Report{})

				got := a.says("finish_report", args{"id": report.ID, "reply": "Done.", "live": live})

				if want := savedAsDraft(report); got != want {
					t.Errorf("the answer is %q, want %q", got, want)
				}
				if reply := a.reply(report); reply.State != models.ReplyDraft || reply.Body == "Done." && reply.ImagePath == nil {
					t.Errorf("the reply was stored as %+v", reply)
				}
				if stored := a.stored(report); stored.Status != models.StatusNew {
					t.Errorf("the report is %s", stored.Status)
				}
				a.AssertDatabaseCount("feedback_comments", 0)
			})
		}
	}
}

func TestADeveloperWhoLostTheBoardMeanwhileSendsNothing(t *testing.T) {
	t.Parallel()
	a := newSender(t, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Listeners = append(options.Listeners, laravel.Listen(func(ctx context.Context, _ model.Created[models.PreparedReply]) error {
			_, err := db.Table("users").Update(ctx, db.Values{"is_developer": false})

			return err
		}))
	}))
	report := a.report(models.Report{})

	got := a.says("finish_report", args{"id": report.ID, "reply": "Done.", "live": true})

	if want := savedAsDraft(report); got != want {
		t.Errorf("the answer is %q, want %q", got, want)
	}
	if reply := a.reply(report); reply.State != models.ReplyDraft {
		t.Errorf("the reply was stored as %+v, want a draft", reply)
	}
	a.AssertDatabaseCount("feedback_comments", 0)
}
