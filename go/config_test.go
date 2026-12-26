package feedbackboard_test

import (
	"net/http"
	"strings"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/laraveltest"
	"go.laravel.com/mailtest"
	"go.laravel.com/model"
	"go.laravel.com/urls"
	"go.laravel.com/webtest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// start is the start of an app with the given variables and settings.
func start(env map[string]string, configure ...func(cfg *feedbackboard.Config)) error {
	app, err := laravel.New(laravel.Options{
		Config:   laraveltest.Config(),
		Env:      config.NewEnv(env),
		Packages: []laravel.Package{feedbackboard.New[testapp.User](configure...)},
	})
	if err != nil {
		return err
	}

	return app.Close()
}

func TestSettingsThatCannotWorkStopTheApp(t *testing.T) {
	for name, test := range map[string]struct {
		change func(cfg *feedbackboard.Config)
		want   string
	}{
		"no project":       {func(cfg *feedbackboard.Config) { cfg.Project = "" }, "Project is empty"},
		"no user type":     {func(cfg *feedbackboard.Config) { cfg.UserType = "" }, "UserType is empty"},
		"no prefix":        {func(cfg *feedbackboard.Config) { cfg.RoutePrefix = "/" }, `RoutePrefix is ""`},
		"a parameter":      {func(cfg *feedbackboard.Config) { cfg.RoutePrefix = "{team}/support" }, `RoutePrefix is "{team}/support"`},
		"an unknown theme": {func(cfg *feedbackboard.Config) { cfg.Theme = "auto" }, `Theme is "auto", which isn't one of class, system, light, dark`},
		"no reports":       {func(cfg *feedbackboard.Config) { cfg.ReportsPerMinute = 0 }, "ReportsPerMinute must be at least 1"},
		"not an address": {func(cfg *feedbackboard.Config) {
			cfg.DeveloperEmails = []string{"dev@localhost", "Omar <omar@example.test>"}
		}, `DeveloperEmails has "Omar <omar@example.test>", which isn't an address`},
		"an unknown disk":  {func(cfg *feedbackboard.Config) { cfg.Attachments.Disk = "s4" }, `Attachments.Disk is "s4", but the app has no disk with that name`},
		"no folder":        {func(cfg *feedbackboard.Config) { cfg.Attachments.Directory = "" }, `Attachments.Directory is ""`},
		"a folder above":   {func(cfg *feedbackboard.Config) { cfg.Attachments.Directory = "../files" }, `Attachments.Directory is "../files"`},
		"no size":          {func(cfg *feedbackboard.Config) { cfg.Attachments.MaxKB = 0 }, "Attachments.MaxKB must be at least 1"},
		"no files":         {func(cfg *feedbackboard.Config) { cfg.Attachments.MaxFiles = 0 }, "Attachments.MaxFiles must be at least 1"},
		"no types":         {func(cfg *feedbackboard.Config) { cfg.Attachments.Extensions = []string{" ", "."} }, "Attachments.Extensions is empty"},
		"unknown outcomes": {func(cfg *feedbackboard.Config) { cfg.MCP.Outcomes = "all" }, `MCP.Outcomes is "all", which isn't one of off, drafts, send`},
		"no agent server":  {func(cfg *feedbackboard.Config) { cfg.MCP.Enabled = true }, "MCP is enabled, but MCP.Server is missing: set it to mcp.Server"},
		"no requests":      {func(cfg *feedbackboard.Config) { cfg.MCP.RequestsPerMinute = 0 }, "MCP.RequestsPerMinute must be at least 1"},
		"no images":        {func(cfg *feedbackboard.Config) { cfg.MCP.MaxImages = 0 }, "MCP.MaxImages must be at least 1"},
		"no image size":    {func(cfg *feedbackboard.Config) { cfg.MCP.MaxImageKB = 0 }, "MCP.MaxImageKB must be at least 1"},
		"no words":         {func(cfg *feedbackboard.Config) { cfg.MCP.ReplyMaxChars = 0 }, "MCP.ReplyMaxChars must be at least 1"},
	} {
		t.Run(name, func(t *testing.T) {
			err := start(nil, test.change)
			if err == nil || !strings.Contains(err.Error(), "feedbackboard: "+test.want) {
				t.Errorf("got the error %v, want %s", err, test.want)
			}
		})
	}
}

func TestEveryProblemIsNamedAtOnce(t *testing.T) {
	err := start(nil, func(cfg *feedbackboard.Config) { cfg.Project, cfg.Theme = "", "auto" })

	if err == nil || !strings.Contains(err.Error(), "Project") || !strings.Contains(err.Error(), "Theme") {
		t.Errorf("got the error %v", err)
	}
}

func TestVariablesThatCannotWorkStopTheApp(t *testing.T) {
	for name, value := range map[string]string{
		"FEEDBACK_BOARD_THEME":        "auto",
		"FEEDBACK_BOARD_DISK":         "s4",
		"FEEDBACK_BOARD_CONTEXT":      "perhaps",
		"FEEDBACK_BOARD_MCP":          "perhaps",
		"FEEDBACK_BOARD_MCP_OUTCOMES": "all",

		"FEEDBACK_BOARD_DEVELOPER_EMAIL": "omar",
	} {
		err := start(map[string]string{name: value})
		if err == nil || !strings.Contains(err.Error(), value) {
			t.Errorf("%s=%s gives the error %v", name, value, err)
		}
	}
	if err := start(nil); err != nil {
		t.Errorf("an app without any variable: %v", err)
	}
}

func first[M any](t *testing.T, client *laraveltest.Client) M {
	t.Helper()
	found, err := model.Query[M]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}

	return found
}

func TestTheVariablesOfAServer(t *testing.T) {
	t.Parallel()
	client := testapp.New(t,
		laraveltest.FakeDisk("public"),
		laraveltest.Env(map[string]string{
			"FEEDBACK_BOARD_PROJECT": "shop",
			"FEEDBACK_BOARD_DISK":    "public",
			"FEEDBACK_BOARD_THEME":   "Dark",

			"FEEDBACK_BOARD_DEVELOPER_EMAIL": "omar@example.test, dana@example.test",
		}),
	)
	sent := mailtest.New(client)
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))
	lena.Get("/feedback-board/api/v1/config").AssertOK().AssertJSONPath("data.theme", "dark")

	res := lena.PostJSON("/feedback-board/api/v1/reports", map[string]any{"type": "bug", "title": "Save fails"}).AssertCreated()
	lena.Upload(testapp.FilesURL(res), nil, webtest.FakeImage("file", "shot.png", 2, 2)).AssertCreated()

	report, file := first[models.Report](t, client), first[models.Attachment](t, client)
	if report.Project != "shop" || file.Disk != "public" {
		t.Errorf("the report is of the project %q, with its file on %q", report.Project, file.Disk)
	}
	client.Disk("public").AssertExists(file.Path)
	if emails := sent.Emails(); len(emails) != 2 || !emails[0].HasTo("omar@example.test") || !emails[1].HasTo("dana@example.test") {
		t.Errorf("%d mails were sent, want one to each developer", len(emails))
	}
}

func TestSettingsInCode(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, testapp.Configure(func(cfg *feedbackboard.Config) {
		cfg.RoutePrefix = "/help/desk/"
		cfg.UserType = "member"
		cfg.Attachments.Directory = "/support/files/"
		cfg.Attachments.Extensions = []string{".PNG", "png", " txt "}
	}))
	user := testapp.CreateUser(t, client, testapp.User{})
	lena := client.ActingAs(user)

	lena.Get("/feedback-board/feedback").AssertNotFound()
	lena.Get("/help/desk/feedback").AssertOK()
	for name, path := range map[string]string{"feedback-board.page": "/help/desk/feedback", "feedback-board.board.page": "/help/desk/feedback/board"} {
		if link, err := urls.Route(client.Context(), name); err != nil || link != testapp.URL+path {
			t.Errorf("the route %s gives %q and the error %v, want %s", name, link, err, path)
		}
	}
	lena.Get("/help/desk/api/v1/config").AssertOK().
		AssertJSONPath("data.urls.my_reports", "http://example.com/help/desk/feedback").
		AssertJSONPath("data.attachments.extensions", []string{"png", "txt"})

	res := lena.PostJSON("/help/desk/api/v1/reports", map[string]any{"type": "bug", "title": "Save fails"}).AssertCreated()
	lena.Upload(testapp.FilesURL(res), nil, webtest.FakeImage("file", "shot.png", 2, 2)).AssertStatus(http.StatusCreated)

	if got := first[models.Report](t, client).Reporter; got != (models.UserRef{Type: "member", ID: models.RefText(user.AuthIdentifier())}) {
		t.Errorf("the reporter is stored as %+v", got)
	}
	if stored := testapp.StoredFiles(t, client); len(stored) != 1 || !strings.HasPrefix(stored[0], "support/files/") {
		t.Errorf("the disk has %v", stored)
	}
}
