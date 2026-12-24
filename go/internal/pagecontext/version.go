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
	info, ok := debug.ReadBuildInfo()
	if !ok {
		return ""
	}

	return commit(info.Settings)
}

func commit(settings []debug.BuildSetting) string {
	for _, setting := range settings {
		if setting.Key == "vcs.revision" && len(setting.Value) >= shortCommitLength {
			return setting.Value[:shortCommitLength]
		}
	}

	return ""
}
