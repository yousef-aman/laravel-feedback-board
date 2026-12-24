package mcp

import (
	"context"
	"encoding/json"
	"fmt"

	sdk "github.com/modelcontextprotocol/go-sdk/mcp"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/agents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

type priorityArguments struct {
	Priority *models.Priority `json:"priority"`
}

func (a *priorityArguments) Rules() validation.Rules {
	return validation.For(a, rule.Field(&a.Priority,
		rule.Present,
		rule.When(a.Priority != nil, rule.Required.Message("The selected priority is invalid.")),
		rule.In(models.Priorities...),
	))
}

func setPriority() tool {
	return tool{
		definition: &sdk.Tool{
			Name:        "set_priority",
			Title:       "Set Report Priority",
			Description: "Set or clear a report's priority. Nothing is sent to the reporter.",
			Annotations: &sdk.ToolAnnotations{Title: "Set Report Priority", DestructiveHint: new(false), IdempotentHint: true},
			InputSchema: json.RawMessage(`{
				"type": "object",
				"properties": {
					"id": {"type": "integer", "minimum": 1, "description": "The report id."},
					"priority": {
						"type": ["string", "null"], "enum": ["low", "medium", "high", "urgent", null],
						"description": "One of low, medium, high, urgent, or null to clear the priority. Always pass this argument."
					}
				},
				"required": ["id", "priority"]
			}`),
		},
		call: onReport(func(ctx context.Context, call reportCall[priorityArguments]) (*sdk.CallToolResult, error) {
			priority := call.arguments.Priority
			if err := reports.SetPriority(ctx, call.report.ID, priority, agents.From(ctx).Key.Owner); err != nil {
				return nil, err
			}
			if priority == nil {
				return say(fmt.Sprintf("Report %d priority cleared.", call.report.ID)), nil
			}

			return say(fmt.Sprintf("Report %d priority set to %s.", call.report.ID, *priority)), nil
		}),
	}
}
