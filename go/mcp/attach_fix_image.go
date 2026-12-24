package mcp

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"

	sdk "github.com/modelcontextprotocol/go-sdk/mcp"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/agents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

func attachFixImage(settings agents.Settings) tool {
	return tool{
		definition: &sdk.Tool{
			Name:  "attach_fix_image",
			Title: "Attach Fix Image",
			Description: "Get a one-time upload command for an after screenshot on a report's prepared reply. " +
				"Run the command, then tell the developer. The reply goes back to draft.",
			Annotations: &sdk.ToolAnnotations{Title: "Attach Fix Image", DestructiveHint: new(false)},
			InputSchema: json.RawMessage(`{
				"type": "object",
				"properties": {
					"id": {"type": "integer", "minimum": 1, "description": "The report id."}
				},
				"required": ["id"]
			}`),
		},
		call: onReport(func(ctx context.Context, call reportCall[struct{}]) (*sdk.CallToolResult, error) {
			if !settings.AcceptsImages {
				return nil, refusal("This app does not accept images.")
			}
			reply, err := settings.Replies.Waiting(ctx, call.report)
			if err != nil {
				return nil, err
			}
			nothingWaits := refusal(fmt.Sprintf("Report %d has no prepared reply. Call finish_report first with live: false.", call.report.ID))
			if reply == nil {
				return nil, nothingWaits
			}
			token, err := settings.Replies.ExpectImage(ctx, *reply)
			if _, gone := errors.AsType[reports.Problem](err); gone {
				return nil, nothingWaits
			}
			if err != nil {
				return nil, err
			}
			address, err := links.AfterImage(ctx, reply.ID, token)
			if err != nil {
				return nil, err
			}

			return say(fmt.Sprintf("The developer sees the image on the board before anything is sent. The link works once and expires in %d minutes.\n\ncurl -sS -F image=@FILE \"%s\"",
				int(reports.ImageWait.Minutes()), address)), nil
		}),
	}
}
