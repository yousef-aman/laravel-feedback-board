package models_test

import (
	"encoding/json/v2"
	"testing"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

func TestAStoredKeyMayBeANumber(t *testing.T) {
	for stored, want := range map[string]models.RefText{
		`{"assignee_type":"user","assignee_id":"7"}`:  "7",
		`{"assignee_type":"user","assignee_id":7}`:    "7",
		`{"assignee_type":null,"assignee_id":null}`:   "",
		`{"is_internal":false}`:                       "",
		`{"assignee_type":"user","assignee_id":"7a"}`: "7a",
	} {
		var properties models.ActivityProperties
		if err := json.Unmarshal([]byte(stored), &properties); err != nil {
			t.Errorf("%s: %v", stored, err)
		}
		if properties.AssigneeID != want {
			t.Errorf("%s has the assignee %q, want %q", stored, properties.AssigneeID, want)
		}
	}
	if err := json.Unmarshal([]byte(`{"assignee_id":[7]}`), new(models.ActivityProperties)); err == nil {
		t.Error("a list as a key gave no error")
	}
}
