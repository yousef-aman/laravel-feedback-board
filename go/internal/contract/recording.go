package contract

import (
	"encoding/json/v2"
	"fmt"
	"path/filepath"
	"reflect"
	"regexp"
	"strings"
)

// What the app's key, its users or the version of the package changes is a fixed word in a recording.
var fixedWords = []struct {
	pattern *regexp.Regexp
	word    string
}{
	{regexp.MustCompile(`\buser=[0-9a-f]+`), "user=USER"},
	{regexp.MustCompile(`\bsignature=[0-9a-f]{64}`), "signature=SIGNATURE"},
	{regexp.MustCompile(`/vendor/feedback-board/feedback-board\.css\?id=\w+`), "/feedback-board/assets/stylesheet?id=VERSION"},
	{regexp.MustCompile(`/vendor/feedback-board/editor\.js\?id=\w+`), "/feedback-board/assets/editor?id=VERSION"},
	{regexp.MustCompile(`\b[0-9a-f]{64}\b`), "HASH"},
	{regexp.MustCompile(`\bfbk_\w{48}\b`), "fbk_KEY"},
}

// sessionGuard is in the queries of apps that have more than one kind of user.
var sessionGuard = regexp.MustCompile(`\bguard=\w+&`)

// AssertRecorded has the last word: a recording is never changed to fit an answer.
func (s *Scenario) AssertRecorded(name, answer string) {
	s.t.Helper()
	var want, got any
	read(s.t, filepath.Join(s.folder, name+".json"), &want)
	if err := json.Unmarshal([]byte(answer), &got); err != nil {
		s.t.Fatalf("%s: the answer isn't JSON: %v\n%s", name, err, answer)
	}
	want = eachText(want, func(text string) string { return sessionGuard.ReplaceAllString(text, "") })
	got = eachText(got, func(text string) string {
		for _, fixed := range fixedWords {
			text = fixed.pattern.ReplaceAllString(text, fixed.word)
		}

		return text
	})
	if differences := compare("", want, got); len(differences) > 0 {
		s.t.Errorf("the answer differs from the recording %s:\n%s", name, strings.Join(differences, "\n"))
	}
}

func eachText(value any, change func(text string) string) any {
	switch value := value.(type) {
	case string:
		return change(value)
	case []any:
		for i := range value {
			value[i] = eachText(value[i], change)
		}
	case map[string]any:
		for key := range value {
			value[key] = eachText(value[key], change)
		}
	}

	return value
}

func compare(path string, want, got any) []string {
	switch want := want.(type) {
	case map[string]any:
		if got, ok := got.(map[string]any); ok {
			return compareObjects(path, want, got)
		}
	case []any:
		if got, ok := got.([]any); ok && len(got) == len(want) {
			var differences []string
			for i := range want {
				differences = append(differences, compare(fmt.Sprintf("%s.%d", path, i), want[i], got[i])...)
			}

			return differences
		}
	}
	if reflect.DeepEqual(want, got) {
		return nil
	}

	return []string{fmt.Sprintf("  %s is %s, want %s", strings.TrimPrefix(path, "."), short(got), short(want))}
}

func compareObjects(path string, want, got map[string]any) []string {
	var differences []string
	for key, value := range want {
		if _, ok := got[key]; !ok {
			differences = append(differences, fmt.Sprintf("  %s is missing", strings.TrimPrefix(path+"."+key, ".")))
			continue
		}
		differences = append(differences, compare(path+"."+key, value, got[key])...)
	}
	for key := range got {
		if _, ok := want[key]; !ok {
			differences = append(differences, fmt.Sprintf("  %s is not in the recording", strings.TrimPrefix(path+"."+key, ".")))
		}
	}

	return differences
}

func short(value any) string {
	text, err := json.Marshal(value)
	if err != nil {
		return err.Error()
	}
	if characters := []rune(string(text)); len(characters) > 200 {
		return string(characters[:200]) + "..."
	}

	return string(text)
}
