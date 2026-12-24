package handlers_test

import (
	"encoding/json/v2"
	"io/fs"
	"testing"
	"testing/fstest"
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
