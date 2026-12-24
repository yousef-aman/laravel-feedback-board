package handlers_test

import (
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"net/http"
	"net/http/httptest"
	"net/url"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"go.laravel.com/cache"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

const keysPath = boardPath + "/api/v1/agent-keys"

func revokePath(id any) string {
	return fmt.Sprintf("%s/%v/revoke", keysPath, id)
}

// withAgents lets keys do as much as the given setting.
func withAgents(outcomes string) laraveltest.Option {
	return testapp.Configure(func(cfg *feedbackboard.Config) {
		cfg.MCP.Enabled, cfg.MCP.Outcomes = true, outcomes
	})
}

func createKey(t *testing.T, client *laraveltest.Client, owner *testapp.User, key models.AgentKey) models.AgentKey {
	t.Helper()
	key.Owner = models.UserRef{Type: "user", ID: models.RefText(owner.AuthIdentifier())}
	hash := sha256.Sum256([]byte(key.Name + owner.AuthIdentifier()))
	key.KeyHash = hex.EncodeToString(hash[:])
	if key.Level == "" {
		key.Level = models.LevelNotes
	}
	if err := model.Create(client.Context(), &key); err != nil {
		t.Fatal(err)
	}

	return key
}

func keyNames(t *testing.T, client *laraveltest.Client) []string {
	t.Helper()
	names, err := model.Query[models.AgentKey]().OrderBy("id").Pluck[string](client.Context(), "name")
	if err != nil {
		t.Fatal(err)
	}

	return names
}

// eachKeyRequest sends the three requests about keys, of which the last one names the given key.
func eachKeyRequest(t *testing.T, as *laraveltest.Client, key models.AgentKey, status int) {
	t.Helper()
	as.GetJSON(keysPath).AssertStatus(status)
	as.PostJSON(keysPath, map[string]any{"name": "phone", "level": "notes"}).AssertStatus(status)
	as.PostJSON(revokePath(key.ID), nil).AssertStatus(status)
}

func TestWhoMayHaveAgentKeys(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, withAgents("off"))
	omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})
	laptop := createKey(t, client, omar, models.AgentKey{Name: "laptop"})

	eachKeyRequest(t, client, laptop, http.StatusUnauthorized)
	eachKeyRequest(t, client.ActingAs(testapp.CreateUser(t, client, testapp.User{})), laptop, http.StatusForbidden)

	if names := keyNames(t, client); !slices.Equal(names, []string{"laptop"}) {
		t.Errorf("the keys are now %v", names)
	}
}

func TestAnAppWithoutAgentsHasNoKeys(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})
	laptop := createKey(t, client, omar, models.AgentKey{Name: "laptop"})

	eachKeyRequest(t, client.ActingAs(omar), laptop, http.StatusNotFound)
	eachKeyRequest(t, client.ActingAs(testapp.CreateUser(t, client, testapp.User{})), laptop, http.StatusNotFound)

	client.AssertModelExists(&laptop)
}

func TestADeveloperSeesTheirOwnKeys(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, withAgents("drafts"))
	noon := time.Date(2026, 10, 31, 12, 0, 0, 0, time.UTC)
	client.TravelTo(noon)
	omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})
	desktop := createKey(t, client, omar, models.AgentKey{Name: "desktop", Level: models.LevelDrafts})
	phone := createKey(t, client, omar, models.AgentKey{Name: "phone", Level: "everything"})
	client.Travel(time.Hour)
	laptop := createKey(t, client, omar, models.AgentKey{Name: "laptop", LastUsedAt: new(noon.Add(90 * time.Minute))})
	createKey(t, client, testapp.CreateUser(t, client, testapp.User{IsDeveloper: true}), models.AgentKey{Name: "not mine"})

	client.ActingAs(omar).GetJSON(keysPath).AssertOK().AssertExactJSON(map[string]any{"data": []any{
		map[string]any{"id": laptop.ID, "name": "laptop", "level": "notes", "created_at": "2026-10-31T13:00:00+00:00", "last_used_at": "2026-10-31T13:30:00+00:00"},
		map[string]any{"id": phone.ID, "name": "phone", "level": "notes", "created_at": "2026-10-31T12:00:00+00:00", "last_used_at": nil},
		map[string]any{"id": desktop.ID, "name": "desktop", "level": "drafts", "created_at": "2026-10-31T12:00:00+00:00", "last_used_at": nil},
	}})
}

func TestANewKeyIsShownOnce(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, withAgents("drafts"))
	omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})

	res := client.ActingAs(omar).PostJSON(keysPath, map[string]any{"name": " laptop ", "level": "drafts"}).
		AssertCreated().AssertHeader("Cache-Control", "no-store, private")

	plain := res.JSON[struct {
		Data struct {
			Plain string `json:"plain"`
		} `json:"data"`
	}]().Data.Plain
	if random, ok := strings.CutPrefix(plain, "fbk_"); !ok || len(random) != 48 {
		t.Errorf("the key is %q", plain)
	}
	hash := sha256.Sum256([]byte(plain))
	client.AssertDatabaseHas("feedback_agent_keys", map[string]any{
		"owner_type": "user", "owner_id": omar.AuthIdentifier(), "name": "laptop", "level": "drafts",
		"key_hash": hex.EncodeToString(hash[:]), "last_used_at": nil,
	})
	for name, values := range res.Header {
		if strings.Contains(strings.Join(values, " "), plain) {
			t.Errorf("the header %s has the key", name)
		}
	}
	client.ActingAs(omar).GetJSON(keysPath).AssertOK().AssertDontSee(plain).AssertJSONPath("data.0.name", "laptop")
}

func TestTheAddressForAnAgent(t *testing.T) {
	t.Parallel()

	for name, test := range map[string]struct{ appURL, requested, want string }{
		"a proxy ends TLS":          {"https://app.test", "http://app.test", "https://app.test/feedback-board/mcp"},
		"a proxy on another port":   {"https://app.test:8443", "http://app.test", "https://app.test:8443/feedback-board/mcp"},
		"a host of its own":         {"https://other.test", "http://app.test", "http://app.test/feedback-board/mcp"},
		"an app without TLS at all": {"http://app.test", "http://app.test", "http://app.test/feedback-board/mcp"},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			client := testapp.New(t, withAgents("off"), laraveltest.Env(map[string]string{"APP_URL": test.appURL}))
			omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})
			request := httptest.NewRequest(http.MethodPost, test.requested+keysPath, strings.NewReader(`{"name": "laptop", "level": "notes"}`))
			request.Header.Set("Content-Type", "application/json")

			res := client.ActingAs(omar).Do(request).AssertCreated()

			if want := "claude mcp add --transport http feedback-acme " + test.want + " --header "; !strings.Contains(string(res.Body), want) {
				t.Errorf("the answer is %s, want %q in it", res.Body, want)
			}
		})
	}
}

func TestTheFieldsOfAKeyAreChecked(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, withAgents("drafts"))
	omar := client.ActingAs(testapp.CreateUser(t, client, testapp.User{IsDeveloper: true}))

	for name, test := range map[string]struct {
		body    map[string]any
		invalid []string
	}{
		"nothing":                       {map[string]any{}, []string{"name", "level"}},
		"a long name":                   {map[string]any{"name": strings.Repeat("م", 61), "level": "notes"}, []string{"name"}},
		"a NUL character":               {map[string]any{"name": "lap\x00top", "level": "notes"}, []string{"name"}},
		"more than the app allows":      {map[string]any{"name": "laptop", "level": "send"}, []string{"level"}},
		"a level that nobody has heard": {map[string]any{"name": "laptop", "level": "admin"}, []string{"level"}},
	} {
		t.Run(name, func(t *testing.T) {
			omar.PostJSON(keysPath, test.body).AssertUnprocessable().AssertInvalid(test.invalid...).AssertJSONCount("errors", len(test.invalid))
		})
	}
	omar.WithHeader("Accept", "application/json").Post(keysPath, url.Values{"name": {"Caf\xE9"}, "level": {"notes"}}).
		AssertUnprocessable().AssertInvalid("name").AssertJSONCount("errors", 1)
	client.AssertDatabaseEmpty("feedback_agent_keys")

	omar.PostJSON(keysPath, map[string]any{"name": strings.Repeat("م", 60), "level": "notes"}).AssertCreated()
}

func TestADeveloperHasTenKeysAtMost(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, withAgents("off"))
	omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})
	for number := range 10 {
		createKey(t, client, omar, models.AgentKey{Name: fmt.Sprintf("key %d", number)})
	}
	phone := map[string]any{"name": "phone", "level": "notes"}

	client.ActingAs(omar).PostJSON(keysPath, phone).AssertConflict().
		AssertExactJSON(map[string]any{"message": "You have 10 keys. Revoke one first.", "code": "limit"})
	client.AssertDatabaseCount("feedback_agent_keys", 10)

	dana := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})
	client.ActingAs(dana).PostJSON(keysPath, phone).AssertCreated()
}

func TestAKeyWaitsForAnotherOneOfTheSameDeveloper(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, withAgents("off"))
	omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})
	lock := cache.Lock("feedback-board:agent-keys:user:"+omar.AuthIdentifier(), time.Minute)
	if ok, err := lock.Acquire(client.Context()); !ok || err != nil {
		t.Fatalf("the lock isn't free: %v", err)
	}

	client.ActingAs(omar).PostJSON(keysPath, map[string]any{"name": "phone", "level": "notes"}).AssertConflict().
		AssertExactJSON(map[string]any{"message": "Try again in a moment.", "code": "busy"})
	client.AssertDatabaseEmpty("feedback_agent_keys")
}

func TestOnlyOneOfTwoRequestsGetsTheLastKey(t *testing.T) {
	t.Parallel()
	client := testapp.NewIsolated(t, withAgents("off"))
	omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})
	for number := range 9 {
		createKey(t, client, omar, models.AgentKey{Name: fmt.Sprintf("key %d", number)})
	}

	var statuses [4]int
	var requests sync.WaitGroup
	for i := range statuses {
		as := client.ActingAs(omar)
		requests.Go(func() {
			statuses[i] = as.PostJSON(keysPath, map[string]any{"name": "phone", "level": "notes"}).Status
		})
	}
	requests.Wait()

	slices.Sort(statuses[:])
	if want := [4]int{http.StatusCreated, http.StatusConflict, http.StatusConflict, http.StatusConflict}; statuses != want {
		t.Errorf("the answers were %v, want %v", statuses, want)
	}
	client.AssertDatabaseCount("feedback_agent_keys", 10)
}

func TestRevokingAKey(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, withAgents("off"))
	omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})
	dana := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})
	laptop := createKey(t, client, omar, models.AgentKey{Name: "laptop"})
	createKey(t, client, omar, models.AgentKey{Name: "phone"})
	as := client.ActingAs(omar)

	client.ActingAs(dana).PostJSON(revokePath(laptop.ID), nil).AssertOK().AssertExactJSON(map[string]any{"data": []any{}})
	for _, unknown := range []any{laptop.ID + 1000, "99999999999999999999"} {
		as.PostJSON(revokePath(unknown), nil).AssertOK().AssertJSONCount("data", 2)
	}
	as.PostJSON(revokePath("laptop"), nil).AssertNotFound()
	client.AssertDatabaseCount("feedback_agent_keys", 2)

	as.PostJSON(revokePath(laptop.ID), nil).AssertOK().AssertJSONCount("data", 1).AssertJSONPath("data.0.name", "phone")
	client.AssertModelMissing(&laptop)
}

func TestWhatARevokedKeyApprovedIsADraftAgain(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, withAgents("send"))
	omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})
	dana := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})
	laptop := createKey(t, client, omar, models.AgentKey{Name: "laptop", Level: models.LevelSend})
	approved := func(via models.Via) models.PreparedReply {
		return testapp.CreatePreparedReply(t, client, omar, models.PreparedReply{
			ReportID:    testapp.CreateReport(t, client, omar, models.Report{}).ID,
			State:       models.ReplyApproved,
			AgentKeyID:  &laptop.ID,
			ApprovedBy:  omar.Ref(),
			ApprovedVia: &via,
		})
	}
	throughTheKey, onTheBoard := approved(models.ViaTerminal), approved(models.ViaBoard)
	assertStates := func(want ...models.ReplyState) {
		t.Helper()
		got := []models.ReplyState{client.Find[models.PreparedReply](throughTheKey.ID).State, client.Find[models.PreparedReply](onTheBoard.ID).State}
		if !slices.Equal(got, want) {
			t.Errorf("the replies are %v, want %v", got, want)
		}
	}

	client.ActingAs(dana).PostJSON(revokePath(laptop.ID), nil).AssertOK()
	assertStates(models.ReplyApproved, models.ReplyApproved)
	client.ActingAs(omar).PostJSON(revokePath(laptop.ID), nil).AssertOK()
	assertStates(models.ReplyDraft, models.ReplyApproved)
}
