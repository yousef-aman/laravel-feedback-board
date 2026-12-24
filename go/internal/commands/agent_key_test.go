package commands_test

import (
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"regexp"
	"strings"
	"testing"
	"time"

	"go.laravel.com/cache"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func withAgents(outcomes string) laraveltest.Option {
	return testapp.Configure(func(cfg *feedbackboard.Config) {
		cfg.MCP.Enabled, cfg.MCP.Outcomes = true, outcomes
	})
}

func createKey(client *laraveltest.Client, with ...string) *laraveltest.CommandResult {
	return client.CommandArgs(append([]string{"feedback-board:agent-key"}, with...))
}

// assertRefused also checks that a script finds no key in the output.
func assertRefused(t *testing.T, created *laraveltest.CommandResult, message string) {
	t.Helper()
	created.AssertExitCode(1).AssertErrorOutputContains(message)
	if created.Stdout != "" {
		t.Errorf("printed %q", created.Stdout)
	}
}

func TestAKeyFromTheConsole(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, withAgents("drafts"))
	omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})

	created := createKey(client, "--name=Laptop", "--level=drafts", omar.AuthIdentifier()).AssertSuccessful()

	plain, _, _ := strings.Cut(created.Stdout, "\n")
	if !regexp.MustCompile(`^fbk_[A-Za-z0-9]{48}$`).MatchString(plain) {
		t.Errorf("the key is %q", plain)
	}
	if want := plain + "\n\nclaude mcp add --transport http feedback-acme https://app.test/feedback-board/mcp --header \"Authorization: Bearer " + plain + "\"\n"; created.Stdout != want {
		t.Errorf("printed %q, want %q", created.Stdout, want)
	}
	hash := sha256.Sum256([]byte(plain))
	client.AssertDatabaseHas("feedback_agent_keys", map[string]any{
		"owner_type": "user", "owner_id": omar.AuthIdentifier(),
		"name": "Laptop", "level": "drafts", "key_hash": hex.EncodeToString(hash[:]),
	})
}

func TestAKeyWithoutOptionsIsForNotes(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, withAgents("send"))
	omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})

	createKey(client, omar.AuthIdentifier()).AssertSuccessful()

	client.AssertDatabaseHas("feedback_agent_keys", map[string]any{"owner_id": omar.AuthIdentifier(), "name": "Console", "level": "notes"})
}

func TestKeysThatTheConsoleRefuses(t *testing.T) {
	t.Parallel()
	const ceiling = "Set FEEDBACK_BOARD_MCP_OUTCOMES to raise it."
	drafts := testapp.New(t, withAgents("drafts"))
	omar := testapp.CreateUser(t, drafts, testapp.User{IsDeveloper: true}).AuthIdentifier()
	lena := testapp.CreateUser(t, drafts, testapp.User{}).AuthIdentifier()

	for name, test := range map[string]struct {
		with []string
		want string
	}{
		"no name":                  {[]string{"--name=", omar}, "The name is required and at most 60 characters."},
		"a long name":              {[]string{"--name=" + strings.Repeat("م", 61), omar}, "The name is required and at most 60 characters."},
		"an unknown level":         {[]string{"--level=admin", omar}, "The level must be notes, drafts or send."},
		"more than the app allows": {[]string{"--level=send", omar}, `The level "send" is above this app's ceiling (drafts). ` + ceiling},
		"nobody":                   {[]string{"999999"}, "User 999999 was not found."},
		"not a key":                {[]string{"omar"}, "User omar was not found."},
		"a reporter":               {[]string{lena}, "User " + lena + " is not a developer."},
	} {
		t.Run(name, func(t *testing.T) {
			assertRefused(t, createKey(drafts, test.with...), test.want)
		})
	}
	drafts.AssertDatabaseEmpty("feedback_agent_keys")

	off := testapp.New(t, withAgents("off"))
	assertRefused(t, createKey(off, "--level=drafts", "1"), `The level "drafts" is above this app's ceiling (notes). `+ceiling)
}

func TestAnAppWithoutAgentsCreatesNoKeyFromTheConsole(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})

	assertRefused(t, createKey(client, omar.AuthIdentifier()),
		"The MCP server needs cfg.MCP.Server = mcp.Server in the app's code and FEEDBACK_BOARD_MCP=true.")
	client.AssertDatabaseEmpty("feedback_agent_keys")
}

func TestTheConsoleCreatesTenKeysAtMost(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, withAgents("off"))
	omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true}).AuthIdentifier()
	for number := range 10 {
		key := models.AgentKey{Owner: models.UserRef{Type: "user", ID: models.RefText(omar)}, Name: "laptop", KeyHash: fmt.Sprintf("%s-%d", omar, number), Level: models.LevelNotes}
		if err := model.Create(client.Context(), &key); err != nil {
			t.Fatal(err)
		}
	}

	assertRefused(t, createKey(client, omar), "User "+omar+" has 10 keys. Revoke one on the board first.")
	client.AssertDatabaseCount("feedback_agent_keys", 10)
}

func TestTheConsoleWaitsForAnotherKeyOfTheDeveloper(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, withAgents("off"))
	omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true}).AuthIdentifier()
	if ok, err := cache.Lock("feedback-board:agent-keys:user:"+omar, time.Minute).Acquire(client.Context()); !ok || err != nil {
		t.Fatalf("the lock isn't free: %v", err)
	}

	assertRefused(t, createKey(client, omar), "Try again in a moment.")
	client.AssertDatabaseEmpty("feedback_agent_keys")
}
