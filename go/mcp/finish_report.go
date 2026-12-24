package mcp

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"regexp"

	sdk "github.com/modelcontextprotocol/go-sdk/mcp"
	"go.laravel.com/config"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/agents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

var commitHash = regexp.MustCompile(`^(?:[0-9a-f]{40}|[0-9a-f]{64})$`)

type finishArguments struct {
	Reply       *string       `json:"reply"`
	Outcome     models.Status `json:"outcome"`
	Live        bool          `json:"live"`
	PullRequest *string       `json:"pr_url"`
	Commit      *string       `json:"commit"`
	Replace     bool          `json:"replace"`
}

func (a *finishArguments) Rules() validation.Rules {
	return validation.For(a,
		rule.Field(&a.Reply, rule.Present),
		rule.Field(&a.Outcome, rule.In(models.StatusResolved, models.StatusDeclined, models.StatusClosed)),
		rule.Field(&a.Live),
		rule.Field(&a.PullRequest),
		rule.Field(&a.Commit, rule.Regex(commitHash.String()).Message("The commit must be 40 or 64 lowercase hex characters.")),
		rule.Field(&a.Replace),
	)
}

func finishReport(settings agents.Settings) tool {
	return tool{
		definition: &sdk.Tool{
			Meta:  needsDeveloper,
			Name:  "finish_report",
			Title: "Finish Report",
			Description: "Prepare the reply that ends a report; a person approves it before the reporter sees it. " +
				"The reply must be plain text with no links or addresses outside the app. " +
				"File or package names written with a dot (config.json, Node.js) count as addresses and are refused, so write them another way.",
			Annotations: &sdk.ToolAnnotations{Title: "Finish Report", DestructiveHint: new(true), OpenWorldHint: new(false)},
			InputSchema: json.RawMessage(`{
				"type": "object",
				"properties": {
					"id": {"type": "integer", "minimum": 1, "description": "The report id."},
					"reply": {"type": "string", "description": "The reply the reporter will read, in plain text."},
					"outcome": {
						"type": "string", "enum": ["resolved", "declined", "closed"], "default": "resolved",
						"description": "How the report ends. Use declined and closed only when the developer asked for them."
					},
					"live": {
						"type": "boolean", "default": false,
						"description": "True when the change is already live for users; ignored for declined and closed."
					},
					"pr_url": {"type": "string", "description": "The https address of the pull request."},
					"commit": {"type": "string", "description": "The commit, 40 or 64 lowercase hex characters."},
					"replace": {"type": "boolean", "default": false, "description": "True to replace a reply that is already approved."}
				},
				"required": ["id", "reply"]
			}`),
		},
		call: onReport(func(ctx context.Context, call reportCall[finishArguments]) (*sdk.CallToolResult, error) {
			text := ""
			if call.arguments.Reply != nil {
				text = *call.arguments.Reply
			}
			text, err := reports.AgentText(api.Clean(text), config.From(ctx).App.URL, settings.ReplyMaxChars)
			if err != nil {
				return nil, err
			}
			if address := call.arguments.PullRequest; address != nil {
				err := reports.LinkPullRequest(ctx, call.report.ID, *address)
				if errors.Is(err, reports.ErrPullRequest) {
					return nil, badPullRequest
				}
				if err != nil {
					return nil, err
				}
			}

			answer, err := finish(ctx, settings, call, text)
			if err != nil {
				return nil, explain(ctx, call.report, err)
			}

			return say(answer), nil
		}),
	}
}

// finish sends or approves the reply if the developer has just agreed to it, and leaves it on the board if not.
func finish(ctx context.Context, settings agents.Settings, call reportCall[finishArguments], text string) (string, error) {
	outcome := models.StatusResolved
	if call.arguments.Outcome != "" {
		outcome = call.arguments.Outcome
	}
	key := agents.From(ctx).Key
	reply, err := settings.Replies.Prepare(ctx, call.report.ID, key, reports.AgentReply{
		Outcome: outcome,
		Body:    text,
		Commit:  call.arguments.Commit,
		Replace: call.arguments.Replace,
	})
	if err != nil {
		return "", err
	}

	if mayAnswer(ctx, call.meta) {
		shown := reply.Fingerprint()
		live := outcome != models.StatusResolved || call.arguments.Live
		if live {
			err = settings.Replies.Send(ctx, *reply, shown, key.Owner, models.ViaTerminal)
		} else {
			err = settings.Replies.Approve(ctx, *reply, shown, key.Owner, models.ViaTerminal)
		}
		switch {
		case err == nil && live:
			return sent(ctx, call.report)
		case err == nil:
			return fmt.Sprintf("Reply approved and waiting on report %d. It is sent when the fix is live: the developer presses \"Fix is live\" on the card, "+
				"the release command runs after a deploy, or you call release_reply.", call.report.ID), nil
		case !staysDraft(err):
			return "", err
		}
	}

	address, err := links.ReportOnBoard(ctx, call.report.ID)

	return fmt.Sprintf("Saved as a draft on report %d: this key or this client cannot send. Tell the developer to review and send it from the board: %s", call.report.ID, address), err
}

// staysDraft holds for a reply that somebody else has to look at.
func staysDraft(err error) bool {
	problem, _ := errors.AsType[reports.Problem](err)

	return problem == reports.ProblemApproverGone || problem == reports.ProblemChanged || problem == reports.ProblemHasImage
}

func sent(ctx context.Context, report models.Report) (string, error) {
	now, err := model.Find[models.Report](ctx, report.ID)

	return fmt.Sprintf("Reply sent to the reporter; report %d is %s.", report.ID, now.Status), err
}

// explain says what an agent can do about a problem with the reply of its report.
func explain(ctx context.Context, report models.Report, err error) error {
	switch problem, _ := errors.AsType[reports.Problem](err); problem {
	case reports.ProblemEnded:
		now, err := model.Find[models.Report](ctx, report.ID)
		if err != nil {
			return err
		}

		return refusal(fmt.Sprintf("Report %d is already %s.", report.ID, now.Status))
	case reports.ProblemApprovedExists:
		return refusal(fmt.Sprintf("Report %d already has an approved reply waiting. Call release_reply when the fix is live, or pass replace: true to prepare another.", report.ID))
	}

	return err
}
