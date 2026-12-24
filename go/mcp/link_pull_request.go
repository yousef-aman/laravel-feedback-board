package mcp

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"

	sdk "github.com/modelcontextprotocol/go-sdk/mcp"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

const badPullRequest refusal = "The URL must be an https link to a pull request, at most 2048 characters."

type linkArguments struct {
	URL string `json:"url"`
}

func (a *linkArguments) Rules() validation.Rules {
	return validation.For(a, rule.Field(&a.URL).Invalid(string(badPullRequest)))
}

func linkPullRequest() tool {
	return tool{
		definition: &sdk.Tool{
			Name:        "link_pull_request",
			Title:       "Link Pull Request",
			Description: "Link a pull request to a report; a second call replaces the link.",
			Annotations: &sdk.ToolAnnotations{Title: "Link Pull Request", IdempotentHint: true},
			InputSchema: json.RawMessage(`{
				"type": "object",
				"properties": {
					"id": {"type": "integer", "minimum": 1, "description": "The report id."},
					"url": {"type": "string", "description": "The https address of the pull request."}
				},
				"required": ["id", "url"]
			}`),
		},
		call: onReport(func(ctx context.Context, call reportCall[linkArguments]) (*sdk.CallToolResult, error) {
			err := reports.LinkPullRequest(ctx, call.report.ID, call.arguments.URL)
			if errors.Is(err, reports.ErrPullRequest) {
				return nil, badPullRequest
			}
			if err != nil {
				return nil, err
			}

			return say(fmt.Sprintf("Pull request linked to report %d.", call.report.ID)), nil
		}),
	}
}
