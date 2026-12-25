package feedbackboard

import (
	"errors"
	"fmt"
	"io/fs"
	"net/mail"
	"regexp"
	"slices"
	"strings"

	"go.laravel.com/config"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/agents"
)

// Config is the board's settings. Those that differ between servers come from
// FEEDBACK_BOARD_* variables, and the functions given to [New] may change any.
type Config struct {
	// Project is the name that new reports are filed under. It is only a
	// label: apps with different users must not share these tables.
	// FEEDBACK_BOARD_PROJECT sets it.
	Project string
	// RoutePrefix starts the address of everything the board serves.
	RoutePrefix string
	// UserType is stored beside the key of each user.
	UserType string
	// Theme is "class" for dark inside an element with the class dark,
	// "system", "light" or "dark". FEEDBACK_BOARD_THEME sets it.
	Theme string
	// Texts replaces some of the board's texts. It holds files such as en.json,
	// in the shape of the package's own and with only the texts that change.
	Texts fs.FS
	// ReportsPerMinute is how many reports one user may send in a minute.
	ReportsPerMinute int
	// DeveloperEmails get the mails about new reports and what their reporters
	// write, unless [Board.NotifyDevelopers] says who does.
	// FEEDBACK_BOARD_DEVELOPER_EMAIL sets it, with commas between them.
	DeveloperEmails []string
	// Mail turns off the mails to developers and reporters when it is false,
	// for an app that listens to the package's events instead.
	Mail bool

	Attachments Attachments
	Context     ReportContext
	MCP         MCP
}

// Attachments is the settings of the files that people send.
type Attachments struct {
	// Disk keeps the files, and should be a private one.
	// FEEDBACK_BOARD_DISK sets it.
	Disk string
	// Directory is the folder on the disk.
	Directory string
	// MaxKB is the most kilobytes in one file.
	MaxKB int
	// MaxFiles is the most files on one report, and on one reply.
	MaxFiles int
	// Extensions are the accepted types, such as png. The content has to agree.
	Extensions []string
	// StripMetadata removes the location and the camera from JPEG, PNG and
	// WebP files.
	StripMetadata bool
}

// ReportContext is the settings of what a report says about its page.
type ReportContext struct {
	// Enabled adds the page's route and code, and the app's version.
	// FEEDBACK_BOARD_CONTEXT sets it.
	Enabled bool
	// AppVersion is the version to add. When it is empty, it is the short
	// commit that go build puts in a program. FEEDBACK_BOARD_APP_VERSION sets
	// it.
	AppVersion string
}

// MCP is the settings of the server that coding agents use.
type MCP struct {
	// Enabled lets developers create keys for agents on the board. It needs a
	// Server. FEEDBACK_BOARD_MCP sets it.
	Enabled bool
	// Server answers the agents. It is mcp.Server, from the package mcp of this
	// module, which an app without agents neither needs nor compiles.
	Server agents.Server
	// Outcomes is the most that any key allows: "off" for notes, "drafts" for
	// replies that a developer sends, or "send". FEEDBACK_BOARD_MCP_OUTCOMES
	// sets it.
	Outcomes string
	// ReplyMaxChars is the most characters in a reply that an agent wrote, also
	// after a developer has edited it.
	ReplyMaxChars int
	// RequestsPerMinute is how many requests one key may send in a minute.
	RequestsPerMinute int
	// MaxImages is the most screenshots in one answer.
	MaxImages int
	// MaxImageKB is the most kilobytes of a screenshot in an answer. A larger
	// one is only mentioned.
	MaxImageKB int
}

var (
	themes   = []string{"class", "system", "light", "dark"}
	outcomes = []string{"off", "drafts", "send"}

	routePrefix = regexp.MustCompile(`^[\w.~-]+(/[\w.~-]+)*$`)
)

func readConfig(env *config.Env) Config {
	return Config{
		Project:          env.String("FEEDBACK_BOARD_PROJECT", "default"),
		RoutePrefix:      "feedback-board",
		UserType:         "user",
		Theme:            env.Value("FEEDBACK_BOARD_THEME", "class", oneOf(themes)),
		ReportsPerMinute: 10,
		DeveloperEmails:  env.List("FEEDBACK_BOARD_DEVELOPER_EMAIL"),
		Mail:             true,
		Attachments: Attachments{
			Disk:          env.String("FEEDBACK_BOARD_DISK", "local"),
			Directory:     "feedback-board",
			MaxKB:         10 * 1024,
			MaxFiles:      10,
			Extensions:    []string{"jpg", "jpeg", "png", "gif", "webp", "pdf", "txt", "log"},
			StripMetadata: true,
		},
		Context: ReportContext{
			Enabled:    env.Bool("FEEDBACK_BOARD_CONTEXT", true),
			AppVersion: env.String("FEEDBACK_BOARD_APP_VERSION"),
		},
		MCP: MCP{
			Enabled:           env.Bool("FEEDBACK_BOARD_MCP", false),
			Outcomes:          env.Value("FEEDBACK_BOARD_MCP_OUTCOMES", "off", oneOf(outcomes)),
			RequestsPerMinute: 60,
			ReplyMaxChars:     2000,
			MaxImages:         4,
			MaxImageKB:        3 * 1024,
		},
	}
}

func oneOf(values []string) func(string) (string, error) {
	return func(value string) (string, error) {
		value = strings.ToLower(value)
		if !slices.Contains(values, value) {
			return "", fmt.Errorf("isn't one of %s", strings.Join(values, ", "))
		}

		return value, nil
	}
}

// check runs after code has changed the settings, so it tidies them too.
func (c *Config) check(app *config.Config) error {
	c.RoutePrefix = strings.Trim(c.RoutePrefix, "/")
	c.Attachments.Directory = strings.Trim(c.Attachments.Directory, "/")
	c.Attachments.Extensions = extensions(c.Attachments.Extensions)

	var problems []error
	require := func(ok bool, format string, args ...any) {
		if !ok {
			problems = append(problems, fmt.Errorf("feedbackboard: "+format, args...))
		}
	}
	_, diskExists := app.Filesystems.Disks[c.Attachments.Disk]

	require(c.Project != "", "Project is empty")
	require(c.UserType != "", "UserType is empty")
	require(routePrefix.MatchString(c.RoutePrefix), "RoutePrefix is %q, which isn't a path such as feedback-board", c.RoutePrefix)
	require(slices.Contains(themes, c.Theme), "Theme is %q, which isn't one of %s", c.Theme, strings.Join(themes, ", "))
	require(c.ReportsPerMinute > 0, "ReportsPerMinute must be at least 1")
	for _, address := range c.DeveloperEmails {
		parsed, err := mail.ParseAddress(address)
		require(err == nil && parsed.Address == address, "DeveloperEmails has %q, which isn't an address such as omar@example.com", address)
	}
	require(diskExists, "Attachments.Disk is %q, but the app has no disk with that name", c.Attachments.Disk)
	require(fs.ValidPath(c.Attachments.Directory) && c.Attachments.Directory != ".", "Attachments.Directory is %q, which isn't a folder on the disk", c.Attachments.Directory)
	require(c.Attachments.MaxKB > 0, "Attachments.MaxKB must be at least 1")
	require(c.Attachments.MaxFiles > 0, "Attachments.MaxFiles must be at least 1")
	require(len(c.Attachments.Extensions) > 0, "Attachments.Extensions is empty")
	require(!c.MCP.Enabled || c.MCP.Server != nil, "MCP is enabled, but MCP.Server is missing: set it to mcp.Server, from github.com/yousef-aman/laravel-feedback-board/go/mcp")
	require(slices.Contains(outcomes, c.MCP.Outcomes), "MCP.Outcomes is %q, which isn't one of %s", c.MCP.Outcomes, strings.Join(outcomes, ", "))
	require(c.MCP.RequestsPerMinute > 0, "MCP.RequestsPerMinute must be at least 1")
	require(c.MCP.ReplyMaxChars > 0, "MCP.ReplyMaxChars must be at least 1")
	require(c.MCP.MaxImages > 0, "MCP.MaxImages must be at least 1")
	require(c.MCP.MaxImageKB > 0, "MCP.MaxImageKB must be at least 1")

	return errors.Join(problems...)
}

func extensions(given []string) []string {
	tidy := make([]string, 0, len(given))
	for _, extension := range given {
		extension = strings.ToLower(strings.TrimPrefix(strings.TrimSpace(extension), "."))
		if extension != "" && !slices.Contains(tidy, extension) {
			tidy = append(tidy, extension)
		}
	}

	return tidy
}
