package handlers

import (
	"errors"
	"net/http"
	"strconv"

	"go.laravel.com/auth"
	"go.laravel.com/cache"
	"go.laravel.com/lang"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/agents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

// AgentKeys lets developers manage the keys of their own agents.
type AgentKeys struct {
	// Levels are those of a new key. An app without agents has none.
	Levels  []models.Level
	Replies reports.PreparedReplies
	Texts   *texts.Catalog
}

type agentKey struct {
	ID         int64        `json:"id"`
	Name       string       `json:"name"`
	Level      models.Level `json:"level"`
	CreatedAt  api.Time     `json:"created_at"`
	LastUsedAt *api.Time    `json:"last_used_at"`
}

type issuedKey struct {
	Key     agentKey `json:"key"`
	Plain   string   `json:"plain"`
	Command string   `json:"command"`
	JSON    string   `json:"json"`
}

func (h AgentKeys) Index(r *web.Request) *web.Response {
	if err := h.allow(r); err != nil {
		return web.Fail(err)
	}

	return h.keys(r)
}

func (h AgentKeys) Store(r *web.Request) *web.Response {
	if err := h.allow(r); err != nil {
		return web.Fail(err)
	}
	var form struct {
		Name  string       `json:"name"`
		Level models.Level `json:"level"`
	}
	err := r.ValidateInto(&form,
		rule.Field(&form.Name, rule.Required, api.Text, rule.Max(60)),
		rule.Field(&form.Level, rule.Required, rule.In(h.Levels...)),
	)
	if err != nil {
		return web.Fail(err)
	}

	key, plain, err := agents.IssueKey(r, people.From(r).Ref, form.Name, form.Level)
	if err != nil {
		return web.Fail(h.refusal(r, err))
	}
	connection, err := agents.Connect(r, plain)
	if err != nil {
		return web.Fail(err)
	}

	return api.Answer(issuedKey{
		Key:     describeKey(*key),
		Plain:   plain,
		Command: connection.Command,
		JSON:    connection.JSON,
	}).WithStatus(http.StatusCreated)
}

func (h AgentKeys) Revoke(r *web.Request) *web.Response {
	if err := h.allow(r); err != nil {
		return web.Fail(err)
	}
	// The route takes only digits. A number that is too large becomes the largest one, which is no key.
	id, _ := strconv.ParseInt(r.PathValue("id"), 10, 64)
	if err := agents.RevokeKey(r, h.Replies, people.From(r).Ref, id); err != nil {
		return web.Fail(err)
	}

	return h.keys(r)
}

func (h AgentKeys) allow(r *web.Request) error {
	if len(h.Levels) == 0 {
		return &web.Error{Status: http.StatusNotFound}
	}

	return auth.Allow(people.From(r).Developer)
}

func (h AgentKeys) keys(r *web.Request) *web.Response {
	keys, err := agents.KeysOf(r, people.From(r).Ref)
	if err != nil {
		return web.Fail(err)
	}
	documents := make([]agentKey, len(keys))
	for i, key := range keys {
		documents[i] = describeKey(key)
	}

	return api.Answer(documents)
}

func (h AgentKeys) refusal(r *web.Request, err error) error {
	words := h.Texts.In(lang.Locale(r))
	if errors.Is(err, agents.ErrTooManyKeys) {
		return &api.Refusal{Code: "limit", Message: words.Get("agents.limit")}
	}
	if _, busy := errors.AsType[*cache.LockTimeoutError](err); busy {
		return &api.Refusal{Code: "busy", Message: words.Get("agents.busy")}
	}

	return err
}

func describeKey(key models.AgentKey) agentKey {
	return agentKey{
		ID:   key.ID,
		Name: key.Name,
		// A level that this version doesn't know allows no more than notes.
		Level:      key.Level.AtMost(models.LevelSend),
		CreatedAt:  api.Time(key.CreatedAt),
		LastUsedAt: (*api.Time)(key.LastUsedAt),
	}
}
