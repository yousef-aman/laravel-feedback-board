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
		`{"assignee_type":"user","assignee_id":"7a"}`: "7a",
	} {
		var properties models.ActivityProperties
		if err := json.Unmarshal([]byte(stored), &properties); err != nil {
			t.Errorf("%s: %v", stored, err)
		}
		if properties.Assignee == nil || properties.Assignee.ID != want {
			t.Errorf("%s has the assignee %v, want %q", stored, properties.Assignee, want)
		}
	}
	if err := json.Unmarshal([]byte(`{"assignee_id":[7]}`), new(models.ActivityProperties)); err == nil {
		t.Error("a list as a key gave no error")
	}
}

func TestAReportThatWasGivenBackDiffersFromAnUnknownAssignee(t *testing.T) {
	for stored, properties := range map[string]models.ActivityProperties{
		`{"assignee_type":"user","assignee_id":"7"}`: {Assignee: &models.Assignee{Type: "user", ID: "7"}},
		`{"assignee_type":null,"assignee_id":null}`:  {Assignee: &models.Assignee{}},
		`{}`: {},
	} {
		written, err := json.Marshal(properties)
		if err != nil {
			t.Fatal(err)
		}
		if string(written) != stored {
			t.Errorf("%+v is written as %s, want %s", properties, written, stored)
		}
		var read models.ActivityProperties
		if err := json.Unmarshal([]byte(stored), &read); err != nil {
			t.Fatal(err)
		}
		if (read.Assignee == nil) != (properties.Assignee == nil) {
			t.Errorf("%s is read as %+v", stored, read)
		}
	}
}
