package pagecontext

import (
	"runtime/debug"
	"testing"
)

func TestTheRevisionOfAProgram(t *testing.T) {
	built := []debug.BuildSetting{{Key: "vcs", Value: "git"}, {Key: "vcs.revision", Value: "44bd1930c1f2a3b4"}}
	if got := revisionIn(built); got != "44bd1930c1f2a3b4" {
		t.Errorf("got %q", got)
	}
	if got := revisionIn(built[:1]); got != "" {
		t.Errorf("got %q from a program without a commit", got)
	}
}
