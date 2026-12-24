// Package contract compares the app's answers with the recorded answers of the JSON API.
package contract

import (
	"encoding/json/v2"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"go.laravel.com/config"
	"go.laravel.com/laraveltest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

type Scenario struct {
	Client *laraveltest.Client
	people map[string]*testapp.User
	t      testing.TB
	folder string
}

// Start fills the tables with fixed keys, so its tests can't run in parallel.
func Start(t testing.TB) *Scenario {
	t.Helper()
	folder := filepath.Join(config.Root(), "..", "tests", "contract")
	var scenario data
	read(t, filepath.Join(folder, "scenario.json"), &scenario)

	settings := scenario.Settings
	open := testapp.New
	if strings.HasPrefix(os.Getenv("DATABASE_URL"), "mysql") {
		// A rollback doesn't take the ids back there.
		open = testapp.NewIsolated
	}
	client := open(t,
		laraveltest.Env(map[string]string{"APP_NAME": scenario.App.Name, "APP_LOCALE": scenario.App.Locale}),
		testapp.Configure(func(cfg *feedbackboard.Config) {
			cfg.Attachments.MaxFiles = settings.Attachments.MaxFiles
			cfg.Attachments.MaxKB = settings.Attachments.MaxKB
			cfg.Attachments.Extensions = settings.Attachments.Extensions
			cfg.MCP.Enabled = true
			cfg.MCP.Outcomes = settings.Agents.HighestLevel
		}),
	)
	client.TravelTo(scenario.Now)

	return &Scenario{Client: client, people: insert(t, client, scenario), t: t, folder: folder}
}

// Person knows omar and dana, who are developers, and lena and yara, who send reports.
func (s *Scenario) Person(key string) *testapp.User {
	s.t.Helper()
	person, ok := s.people[key]
	if !ok {
		s.t.Fatalf("the scenario has no person %q", key)
	}

	return person
}

func (s *Scenario) As(key string) *laraveltest.Client {
	s.t.Helper()

	return s.Client.ActingAs(s.Person(key))
}

func read(t testing.TB, file string, target any) {
	t.Helper()
	text, err := os.ReadFile(file)
	if errors.Is(err, fs.ErrNotExist) {
		t.Skipf("%s is missing: the recorded answers are not a part of this module", file)
	}
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(text, target); err != nil {
		t.Fatalf("%s: %v", file, err)
	}
}
