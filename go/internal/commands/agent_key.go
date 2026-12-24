// Package commands holds the board's commands for the console.
package commands

import (
	"context"
	"errors"
	"flag"
	"slices"
	"unicode/utf8"

	laravel "go.laravel.com"
	"go.laravel.com/cache"
	"go.laravel.com/console"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/agents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
)

type AgentKey struct {
	People   people.Directory
	UserType string
	// Levels are those of a new key. An app without agents has none.
	Levels []models.Level

	name  string
	level string
}

func (*AgentKey) Name() string        { return "feedback-board:agent-key" }
func (*AgentKey) Description() string { return "Create an agent key for a developer" }

func (*AgentKey) Arguments() []laravel.Argument {
	return []laravel.Argument{{Name: "user", Description: "The developer's ID", Required: true}}
}

func (c *AgentKey) Flags(flags *flag.FlagSet) {
	flags.StringVar(&c.name, "name", "Console", "The key's `name`")
	flags.StringVar(&c.level, "level", "notes", "The key's `level`: notes, drafts or send")
}

func (c *AgentKey) Run(ctx context.Context, out *console.Console) error {
	refuse := func(format string, args ...any) error {
		out.Errorf(format, args...)

		return console.Exit(1)
	}

	if len(c.Levels) == 0 {
		return refuse("The MCP server needs cfg.MCP.Server = mcp.Server in the app's code and FEEDBACK_BOARD_MCP=true.")
	}
	if c.name == "" || utf8.RuneCountInString(c.name) > 60 {
		return refuse("The name is required and at most 60 characters.")
	}
	level := models.Level(c.level)
	if !slices.Contains(models.Levels, level) {
		return refuse("The level must be notes, drafts or send.")
	}
	if highest := c.Levels[len(c.Levels)-1]; !highest.AtLeast(level) {
		return refuse("The level %q is above this app's ceiling (%s). Set FEEDBACK_BOARD_MCP_OUTCOMES to raise it.", level, highest)
	}

	id := out.Args[0]
	owner := models.UserRef{Type: models.RefText(c.UserType), ID: models.RefText(id)}
	found, err := c.People.Find(ctx, []models.UserRef{owner})
	if err != nil {
		return err
	}
	developer, ok := found[owner]
	if !ok {
		return refuse("User %s was not found.", id)
	}
	if !developer.Developer {
		return refuse("User %s is not a developer.", id)
	}

	_, plain, err := agents.IssueKey(ctx, owner, c.name, level)
	if errors.Is(err, agents.ErrTooManyKeys) {
		return refuse("User %s has %d keys. Revoke one on the board first.", id, agents.MaxKeys)
	}
	if _, busy := errors.AsType[*cache.LockTimeoutError](err); busy {
		return refuse("Try again in a moment.")
	}
	if err != nil {
		return err
	}
	connection, err := agents.Connect(ctx, plain)
	if err != nil {
		return err
	}

	out.Line(plain)
	out.NewLine()
	out.Line(connection.Command)

	return nil
}
