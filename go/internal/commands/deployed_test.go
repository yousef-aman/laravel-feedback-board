package commands

import (
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/laraveltest"
	"go.laravel.com/processtest"
)

func TestTheCommitOfTheProgram(t *testing.T) {
	t.Parallel()
	const (
		built = "44bd1930c1f2a3b444bd1930c1f2a3b444bd1930"
		older = "0123456789abcdef0123456789abcdef01234567"
	)
	// The app has no database, whatever the other tests use.
	client := laraveltest.New(t, laravel.Options{}, laraveltest.Env(map[string]string{"DATABASE_URL": ""}))
	git := processtest.New(client).Respond("git merge-base --is-ancestor "+older+" "+built, processtest.Result{}).PreventStrayProcesses()

	if got := isDeployed(client.Context(), built, built); got != deployed {
		t.Errorf("its own commit gives %v", got)
	}
	git.AssertNothingRan()

	if got := isDeployed(client.Context(), older, built); got != deployed {
		t.Errorf("an older commit gives %v", got)
	}
	for _, commit := range []string{"", "HEAD", older[:39], older + "\n", "0123456789ABCDEF0123456789ABCDEF01234567"} {
		if got := isDeployed(client.Context(), commit, commit); got != unknown {
			t.Errorf("%q gives %v", commit, got)
		}
	}
}
