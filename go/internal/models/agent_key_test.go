package models_test

import (
	"testing"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

func TestAKeyGetsTheLowerOfTwoLevels(t *testing.T) {
	for _, test := range []struct{ key, app, want models.Level }{
		{models.LevelSend, models.LevelNotes, models.LevelNotes},
		{models.LevelSend, models.LevelDrafts, models.LevelDrafts},
		{models.LevelSend, models.LevelSend, models.LevelSend},
		{models.LevelDrafts, models.LevelSend, models.LevelDrafts},
		{models.LevelNotes, models.LevelSend, models.LevelNotes},
		{"admin", models.LevelSend, models.LevelNotes},
		{"", models.LevelSend, models.LevelNotes},
	} {
		if got := test.key.AtMost(test.app); got != test.want {
			t.Errorf("a key with %q in an app with %q may do %q, want %q", test.key, test.app, got, test.want)
		}
	}
}

func TestALevelIncludesTheOnesBeforeIt(t *testing.T) {
	for _, test := range []struct {
		level, needed models.Level
		want          bool
	}{
		{models.LevelNotes, models.LevelNotes, true},
		{models.LevelNotes, models.LevelDrafts, false},
		{models.LevelDrafts, models.LevelDrafts, true},
		{models.LevelDrafts, models.LevelSend, false},
		{models.LevelSend, models.LevelDrafts, true},
		{"admin", models.LevelDrafts, false},
	} {
		if got := test.level.AtLeast(test.needed); got != test.want {
			t.Errorf("%q.AtLeast(%q) = %t", test.level, test.needed, got)
		}
	}
}
