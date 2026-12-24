package mcp

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"net/http"

	sdk "github.com/modelcontextprotocol/go-sdk/mcp"
	laravel "go.laravel.com"
	"go.laravel.com/cache"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

type tool struct {
	definition *sdk.Tool
	call       sdk.ToolHandler
}

// refusal is an error that the agent reads as it is.
type refusal string

func (r refusal) Error() string { return string(r) }

// reportCall asks a tool to do something with one report.
type reportCall[A any] struct {
	report    models.Report
	arguments A
	meta      sdk.Meta
}

type reportArguments struct {
	ID int64 `json:"id"`
}

func (a *reportArguments) Rules() validation.Rules {
	return validation.For(a, rule.Field(&a.ID, rule.Required, rule.Min(1)))
}

// onReport finds the report before it reads the other arguments.
func onReport[A any](run func(ctx context.Context, call reportCall[A]) (*sdk.CallToolResult, error)) sdk.ToolHandler {
	return answering(func(ctx context.Context, request *sdk.CallToolRequest) (*sdk.CallToolResult, error) {
		id, err := argumentsOf[reportArguments](ctx, request)
		if err != nil {
			return nil, err
		}
		report, err := model.Find[models.Report](ctx, id.ID)
		if db.IsNotFound(err) {
			return nil, refusal(fmt.Sprintf("Report %d was not found.", id.ID))
		}
		if err != nil {
			return nil, fmt.Errorf("mcp: finding report %d: %w", id.ID, err)
		}
		arguments, err := argumentsOf[A](ctx, request)
		if err != nil {
			return nil, err
		}

		result, err := run(ctx, reportCall[A]{report: report, arguments: arguments, meta: request.Params.Meta})
		if _, busy := errors.AsType[*cache.LockTimeoutError](err); busy {
			return nil, refusal(fmt.Sprintf("Report %d is busy; try again in a moment.", id.ID))
		}

		return result, err
	})
}

// argumentsOf reads the arguments of a call like the form of a request, whose rules and messages they share.
func argumentsOf[A any](ctx context.Context, call *sdk.CallToolRequest) (A, error) {
	form, err := http.NewRequestWithContext(ctx, http.MethodPost, "/", bytes.NewReader(call.Params.Arguments))
	if err != nil {
		var none A

		return none, err
	}
	form.Header.Set("Content-Type", "application/json")

	return web.NewRequest(form).WithContext(ctx).Validate[A]()
}

// answering gives an error to the agent as the answer of the tool, as an error of the protocol would end its work.
func answering(run sdk.ToolHandler) sdk.ToolHandler {
	return func(ctx context.Context, request *sdk.CallToolRequest) (*sdk.CallToolResult, error) {
		result, err := run(ctx, request)
		if err != nil {
			return failure(ctx, err), nil
		}

		return result, nil
	}
}

func failure(ctx context.Context, err error) *sdk.CallToolResult {
	var message string
	if invalid, ok := errors.AsType[*web.InputError](err); ok {
		message = invalid.Fields[0].Messages[0]
	} else if refused, ok := errors.AsType[refusal](err); ok {
		message = string(refused)
	} else if problem, ok := errors.AsType[reports.Problem](err); ok {
		message = string(problem)
	} else {
		laravel.Report(ctx, err)
		message = "The tool failed; the error was reported to the app."
	}

	result := say(message)
	result.IsError = true

	return result
}

func say(text string) *sdk.CallToolResult {
	return &sdk.CallToolResult{Content: []sdk.Content{&sdk.TextContent{Text: text}}}
}
