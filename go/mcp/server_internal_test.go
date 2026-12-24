package mcp

import (
	"context"
	"net/http"
	"testing"
	"time"

	sdk "github.com/modelcontextprotocol/go-sdk/mcp"
	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/laraveltest"
	"go.laravel.com/routing"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/agents"
)

func TestAPanicEndsOnlyItsRequest(t *testing.T) {
	server := newServer(agents.Settings{Timeout: time.Minute}, []tool{{
		definition: &sdk.Tool{Name: "break", InputSchema: map[string]any{"type": "object"}},
		call:       func(context.Context, *sdk.CallToolRequest) (*sdk.CallToolResult, error) { panic("broken tool") },
	}})
	server.AddPrompt(&sdk.Prompt{Name: "break"}, func(context.Context, *sdk.GetPromptRequest) (*sdk.GetPromptResult, error) { panic("broken prompt") })
	client := laraveltest.New(t, laravel.Options{Routes: laravel.Routes{
		API: func(route *routing.Router, _ *config.Config) {
			route.Handle("/mcp", forAgents(sdk.NewStreamableHTTPHandler(func(*http.Request) *sdk.Server { return server }, &sdk.StreamableHTTPOptions{Stateless: true, JSONResponse: true})))
		},
	}}, laraveltest.Env(map[string]string{"DATABASE_URL": ""}))

	for method, want := range map[string]map[string]any{
		"tools/call": {"result": map[string]any{
			"content": []any{map[string]any{"type": "text", "text": "The tool failed; the error was reported to the app."}}, "isError": true,
		}},
		"prompts/get": {"error": map[string]any{"code": -32603, "message": "Something went wrong while processing the request."}},
	} {
		res := client.PostJSON("/api/mcp", map[string]any{"jsonrpc": "2.0", "id": 1, "method": method, "params": map[string]any{"name": "break"}})

		want["jsonrpc"], want["id"] = "2.0", 1
		res.AssertOK().AssertExactJSON(want)
		if len(res.Reported) != 1 {
			t.Errorf("%s reported %v, want the panic", method, res.Reported)
		}
	}
}
