package handlers_test

import (
	"encoding/json/v2"
	"io/fs"
	"testing"
	"testing/fstest"

	"go.laravel.com/webtest"
)

// texts are an app's own English texts.
func texts(json string) fs.FS {
	return fstest.MapFS{"en.json": {Data: []byte(json)}}
}

func decode(t *testing.T, document string, target any) {
	t.Helper()
	if err := json.Unmarshal([]byte(document), target, json.MatchCaseInsensitiveNames(true)); err != nil {
		t.Fatalf("%v:\n%s", err, document)
	}
}

// onlyInvalid wants errors on the field, and on no other.
func onlyInvalid(t *testing.T, res *webtest.Response, field string) {
	t.Helper()
	var answer struct{ Errors map[string][]string }
	decode(t, res.AssertUnprocessable().Body, &answer)
	if len(answer.Errors) != 1 || len(answer.Errors[field]) == 0 {
		t.Errorf("the errors are %v, want some on %s alone", answer.Errors, field)
	}
}
