package mcp

import (
	"context"
	"encoding/json"
	"fmt"

	sdk "github.com/modelcontextprotocol/go-sdk/mcp"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/agents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

type noteArguments struct {
	Body string `json:"body"`
}

func (a *noteArguments) Rules() validation.Rules {
	return validation.For(a, rule.Field(&a.Body, rule.Required, rule.Max(10000)))
}

func addNote() tool {
	return tool{
		definition: &sdk.Tool{
			Name:        "add_note",
			Title:       "Add Note",
			Description: "Write an internal note on a report; only the app's developers see it.",
			Annotations: &sdk.ToolAnnotations{Title: "Add Note", DestructiveHint: new(false)},
			InputSchema: json.RawMessage(`{
				"type": "object",
				"properties": {
					"id": {"type": "integer", "minimum": 1, "description": "The report id."},
					"body": {"type": "string", "minLength": 1, "maxLength": 10000, "description": "The note text."}
				},
				"required": ["id", "body"]
			}`),
		},
		call: onReport(func(ctx context.Context, call reportCall[noteArguments]) (*sdk.CallToolResult, error) {
			note := &models.Comment{
				ReportID:   call.report.ID,
				Author:     agents.From(ctx).Key.Owner,
				AuthorRole: models.RoleAI,
				Body:       api.Clean(call.arguments.Body),
				IsInternal: true,
			}
			if err := reports.AddComment(ctx, note); err != nil {
				return nil, err
			}

			return say(fmt.Sprintf("Note %d added to report %d.", note.ID, call.report.ID)), nil
		}),
	}
}
