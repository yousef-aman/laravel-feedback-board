package commands

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"strconv"

	laravel "go.laravel.com"
	"go.laravel.com/console"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

type ReleaseReplies struct {
	Replies reports.PreparedReplies
	// SendsAll is whether replies that were approved in a terminal are sent, too.
	SendsAll bool
	// Revision is the commit that the program was built from, if it is known.
	Revision string

	dryRun bool
}

func (*ReleaseReplies) Name() string        { return "feedback-board:release-replies" }
func (*ReleaseReplies) Description() string { return "Send approved replies whose fix is live" }

func (*ReleaseReplies) Arguments() []laravel.Argument {
	return []laravel.Argument{{Name: "REPORT", Description: "Report IDs to send without the live check", Many: true}}
}

func (c *ReleaseReplies) Flags(flags *flag.FlagSet) {
	flags.String("branch", "", "The `branch` that is deployed. It has no effect yet: the commit in the deployed code counts")
	flags.BoolVar(&c.dryRun, "dry-run", false, "Show what would be sent")
}

func (c *ReleaseReplies) Run(ctx context.Context, out *console.Console) error {
	if !c.Replies.Enabled {
		out.Info("Agent outcomes are off, so nothing was sent.")

		return nil
	}
	if len(out.Args) > 0 {
		for _, id := range out.Args {
			answer, err := c.sendRequested(ctx, id)
			if err != nil {
				return err
			}
			out.Linef("Report %s: %s", id, answer)
		}

		return nil
	}

	replies, err := reports.ApprovedFixes(ctx)
	if err != nil {
		return err
	}
	for _, reply := range replies {
		if !c.sends(reply) {
			continue
		}
		answer, err := c.sendLive(ctx, reply)
		if err != nil {
			return err
		}
		out.Linef("Report %d: %s", reply.ReportID, answer)
	}

	return nil
}

func (c *ReleaseReplies) sends(reply models.PreparedReply) bool {
	return c.SendsAll || reply.ApprovedVia != nil && *reply.ApprovedVia == models.ViaBoard
}

const answerOnlyDraft = "the reply is a draft; a person has to approve it first."

func (c *ReleaseReplies) sendRequested(ctx context.Context, id string) (string, error) {
	reportID, err := strconv.ParseInt(id, 10, 64)
	if err != nil {
		return "not found.", nil
	}
	report, err := model.Find[models.Report](ctx, reportID)
	if db.IsNotFound(err) {
		return "not found.", nil
	}
	if err != nil {
		return "", err
	}
	reply, err := reports.NewestWaiting(ctx, report.ID)
	switch {
	case err != nil:
		return "", err
	case reply == nil:
		return "no prepared reply is waiting.", nil
	case reply.State != models.ReplyApproved:
		return answerOnlyDraft, nil
	case !c.sends(*reply):
		return "waiting, a terminal approval is not sent at this ceiling.", nil
	}

	return c.send(ctx, *reply, "sent on request without the live check")
}

func (c *ReleaseReplies) sendLive(ctx context.Context, reply models.PreparedReply) (string, error) {
	if reply.CommitSHA == nil {
		return "cannot tell, no pull request or commit to check.", nil
	}
	switch isDeployed(ctx, *reply.CommitSHA, c.Revision) {
	case deployed:
		return c.send(ctx, reply, "the commit is in the deployed code")
	case notDeployed:
		return "not live yet, the commit is not in the deployed code yet.", nil
	default:
		return "cannot tell, git cannot tell whether the commit is deployed.", ctx.Err()
	}
}

func (c *ReleaseReplies) send(ctx context.Context, reply models.PreparedReply, reason string) (string, error) {
	if c.dryRun {
		return fmt.Sprintf("live, would send (%s).", reason), nil
	}

	err := c.Replies.Release(ctx, reply, models.ViaCommand)
	switch {
	case err == nil:
		return fmt.Sprintf("sent (%s).", reason), nil
	case errors.Is(err, reports.ProblemNotWaiting):
		return "already sent or discarded.", nil
	case errors.Is(err, reports.ProblemEnded):
		return "the report is closed, so the reply was discarded.", nil
	case errors.Is(err, reports.ProblemApproverGone):
		return "the approver is no longer a developer, so the reply went back to draft.", nil
	case errors.Is(err, reports.ProblemOnlyDraft):
		return answerOnlyDraft, nil
	case ctx.Err() != nil:
		return "", ctx.Err()
	}
	// Not wrapped, as the framework reports no timeout of a lock.
	laravel.Report(ctx, fmt.Errorf("commands: sending the reply of report %d: %v", reply.ReportID, err))

	return "failed to send. The log says why.", nil
}
