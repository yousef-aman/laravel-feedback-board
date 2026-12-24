package mcp

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"

	sdk "github.com/modelcontextprotocol/go-sdk/mcp"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/agents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

func releaseReply(settings agents.Settings) tool {
	return tool{
		definition: &sdk.Tool{
			Meta:        needsDeveloper,
			Name:        "release_reply",
			Title:       "Release Reply",
			Description: "Send the approved reply that is waiting on a report, once its fix is live. Call it only when the developer says the fix is live.",
			Annotations: &sdk.ToolAnnotations{Title: "Release Reply", DestructiveHint: new(true), OpenWorldHint: new(false)},
			InputSchema: json.RawMessage(`{
				"type": "object",
				"properties": {
					"id": {"type": "integer", "minimum": 1, "description": "The report id."}
				},
				"required": ["id"]
			}`),
		},
		call: onReport(func(ctx context.Context, call reportCall[struct{}]) (*sdk.CallToolResult, error) {
			address, err := links.ReportOnBoard(ctx, call.report.ID)
			if err != nil {
				return nil, err
			}
			reply, err := settings.Replies.Waiting(ctx, call.report)
			if err != nil {
				return nil, err
			}
			if reply == nil {
				return nil, refusal(fmt.Sprintf("Report %d has no approved reply waiting.", call.report.ID))
			}
			unapproved := refusal(fmt.Sprintf("Report %d has a draft that nobody approved yet. Tell the developer to review and send it from the board: %s", call.report.ID, address))
			if reply.State == models.ReplyDraft {
				return nil, unapproved
			}
			if !mayAnswer(ctx, call.meta) {
				return nil, refusal("This key or client cannot send replies. Tell the developer to press \"Fix is live\" on the card: " + address)
			}

			err = settings.Replies.Release(ctx, *reply, models.ViaTerminal)
			switch problem, _ := errors.AsType[reports.Problem](err); problem {
			case reports.ProblemOnlyDraft:
				return nil, unapproved
			case reports.ProblemApproverGone:
				return nil, refusal(fmt.Sprintf("The person who approved the reply on report %d can no longer manage the board, so it went back to a draft. "+
					"Tell the developer to review and send it from the board: %s", call.report.ID, address))
			}
			if err != nil {
				return nil, explain(ctx, call.report, err)
			}
			answer, err := sent(ctx, call.report)
			if err != nil {
				return nil, err
			}

			return say(answer), nil
		}),
	}
}
