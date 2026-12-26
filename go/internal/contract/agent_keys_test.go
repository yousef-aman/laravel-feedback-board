package contract_test

import (
	"testing"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/contract"
)

func TestTheAgentKeysOfADeveloper(t *testing.T) {
	scenario := contract.Start(t)
	omar := scenario.As("omar")

	scenario.AssertRecorded("agent-keys", omar.GetJSON(api+"/agent-keys").AssertOK().Body)

	issued := omar.PostJSON(api+"/agent-keys", map[string]any{"name": "phone", "level": "drafts"}).AssertCreated()
	scenario.AssertRecorded("agent-keys-issued", issued.Body)
}

func TestRevokingAnAgentKey(t *testing.T) {
	scenario := contract.Start(t)

	left := scenario.As("omar").PostJSON(api+"/agent-keys/1/revoke", nil).AssertOK()
	scenario.AssertRecorded("agent-keys-revoked", left.Body)
}
