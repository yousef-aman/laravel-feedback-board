package pagecontext

import (
	"runtime/debug"
	"strings"
)

const (
	maxVersionLength  = 64
	shortCommitLength = 7
)

func AppVersion(configured string) string {
	version := []rune(strings.TrimSpace(configured))
	if len(version) > 0 {
		return string(version[:min(len(version), maxVersionLength)])
	}
	revision := Revision()

	return revision[:min(len(revision), shortCommitLength)]
}

// Revision is the commit that the program was built from, or empty.
func Revision() string {
	info, ok := debug.ReadBuildInfo()
	if !ok {
		return ""
	}

	return revisionIn(info.Settings)
}

func revisionIn(settings []debug.BuildSetting) string {
	for _, setting := range settings {
		if setting.Key == "vcs.revision" {
			return setting.Value
		}
	}

	return ""
}
