package agents

import (
	"cmp"
	"context"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"fmt"

	"go.laravel.com/config"
	"go.laravel.com/str"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
)

// Connection is how a developer connects an agent, with either of the two.
type Connection struct {
	// Command is for Claude Code.
	Command string
	// JSON is the settings of other agents.
	JSON string
}

type connectedServer struct {
	Type    string            `json:"type"`
	URL     string            `json:"url"`
	Headers map[string]string `json:"headers"`
}

func Connect(ctx context.Context, plain string) (Connection, error) {
	address, err := links.Agents(ctx)
	if err != nil {
		return Connection{}, err
	}
	name := "feedback-" + cmp.Or(str.Slug(str.ASCII(config.From(ctx).App.Name)), "board")
	settings, err := json.Marshal(map[string]map[string]connectedServer{
		"mcpServers": {name: {Type: "http", URL: address, Headers: map[string]string{"Authorization": "Bearer " + plain}}},
	}, jsontext.WithIndent("    "))
	if err != nil {
		return Connection{}, fmt.Errorf("agents: writing the settings of an agent: %w", err)
	}

	return Connection{
		Command: fmt.Sprintf("claude mcp add --transport http %s %s --header \"Authorization: Bearer %s\"", name, address, plain),
		JSON:    string(settings),
	}, nil
}
