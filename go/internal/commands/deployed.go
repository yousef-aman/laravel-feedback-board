package commands

import (
	"context"
	"regexp"
	"strings"
	"time"

	"go.laravel.com/process"
)

type deployment int

const (
	unknown deployment = iota
	notDeployed
	deployed
)

var fullHash = regexp.MustCompile(`^[0-9a-f]{40}([0-9a-f]{24})?$`)

// isDeployed looks for a commit in the history of the running code. Revision is the commit that the program was
// built from. When it is empty, the code in the working directory counts.
func isDeployed(ctx context.Context, commit, revision string) deployment {
	if !fullHash.MatchString(commit) {
		return unknown
	}
	// A program that comes without its repository still knows this much.
	if commit == revision {
		return deployed
	}
	if revision == "" {
		revision = "HEAD"
	}

	git := process.Timeout(10 * time.Second)
	result, err := git.Run(ctx, "git", "merge-base", "--is-ancestor", commit, revision)
	switch {
	case err != nil:
		return unknown
	case result.ExitCode == 0:
		return deployed
	case result.ExitCode == 1:
		return notDeployed
	}

	// A commit that this repository doesn't know yet is in no code of it.
	result, err = git.Run(ctx, "git", "rev-parse", "--is-inside-work-tree")
	if err != nil || result.Failed() || strings.TrimSpace(result.Output) != "true" {
		return unknown
	}

	return notDeployed
}
