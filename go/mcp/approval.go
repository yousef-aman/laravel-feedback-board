package mcp

import (
	"context"
	"slices"
	"strconv"
	"strings"

	sdk "github.com/modelcontextprotocol/go-sdk/mcp"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/agents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// needsDeveloper tells a client to ask its developer before each call of a tool, and to show what will be sent.
var needsDeveloper = sdk.Meta{"anthropic/requiresUserInteraction": true}

// askingClients do as [needsDeveloper] says since the version given.
var askingClients = map[string][]int{"claude-code": {2, 1, 353}}

// mayAnswer holds when the developer has read the reply in the terminal and may send it. Any other client could send
// a reply that no person has seen.
func mayAnswer(ctx context.Context, meta sdk.Meta) bool {
	if !agents.From(ctx).Level.AtLeast(models.LevelSend) {
		return false
	}
	client, _ := meta["io.modelcontextprotocol/clientInfo"].(map[string]any)
	name, _ := client["name"].(string)
	version, _ := client["version"].(string)
	first, known := askingClients[name]

	return known && len(version) <= 100 && since(version, first)
}

// since is false for a version that isn't made of numbers, and for a preview of the first one.
func since(version string, first []int) bool {
	release, _, preview := strings.Cut(version, "-")
	var numbers []int
	for part := range strings.SplitSeq(release, ".") {
		number, err := strconv.Atoi(part)
		if err != nil {
			return false
		}
		numbers = append(numbers, number)
	}
	order := slices.Compare(numbers, first)

	return order > 0 || order == 0 && !preview
}
