package pagecontext_test

import (
	"encoding/json/v2"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/routing"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/pagecontext"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func editOrder(*web.Request) *web.Response { return web.NoContent() }

// newProject is an app with an order page, which Inertia draws from a file of the project.
func newProject(t *testing.T, env map[string]string) *laraveltest.Client {
	t.Helper()
	project := t.TempDir()
	pages := filepath.Join(project, "resources", "js", "pages", "orders")
	if err := os.MkdirAll(pages, 0o755); err != nil {
		t.Fatal(err)
	}
	for _, file := range []string{filepath.Join(pages, "edit.tsx"), filepath.Join(project, "secret.ts")} {
		if err := os.WriteFile(file, nil, 0o644); err != nil {
			t.Fatal(err)
		}
	}

	return testapp.New(t,
		laraveltest.Env(map[string]string{"APP_BASE_PATH": project, "FEEDBACK_BOARD_APP_VERSION": "1.4.0"}),
		laraveltest.Env(env),
		laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
			options.Routes.Web = func(route *routing.Router, _ *config.Config) {
				route.Get("/orders/{order}/edit", editOrder).Name("orders.edit")
				route.View("/about", "home", nil).Name("about")
			}
		}),
	)
}

// contextOf sends a report from a page, and returns what was stored about it as JSON.
func contextOf(t *testing.T, client *laraveltest.Client, page map[string]any) string {
	t.Helper()
	lena := testapp.CreateUser(t, client, testapp.User{})
	client.ActingAs(lena).PostJSON("/feedback-board/api/v1/reports", map[string]any{"type": "bug", "title": "Save fails", "page": page}).AssertCreated()

	report, err := model.Query[models.Report]().OrderByDesc("id").First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	text, err := json.Marshal(report.Meta.V.Context)
	if err != nil {
		t.Fatal(err)
	}

	return string(text)
}

func TestAReportSaysWhatIsBehindItsPage(t *testing.T) {
	t.Parallel()
	client := newProject(t, nil)

	got := contextOf(t, client, map[string]any{
		"url":     "https://app.test/orders/15/edit?token=secret#top",
		"inertia": map[string]any{"component": "orders/edit"},
	})

	want := `{"v":1,"page":{"path":"/orders/15/edit","route":{"name":"orders.edit","uri":"orders/{order}/edit"},` +
		`"handler":{"kind":"function","class":"github.com/yousef-aman/laravel-feedback-board/go/internal/pagecontext_test.editOrder"},` +
		`"inertia":{"component":"orders/edit","file":"resources/js/pages/orders/edit.tsx"}},` +
		`"app":{"version":"1.4.0","environment":"testing","stack":{"language":"go","language_version":"` + strings.TrimPrefix(runtime.Version(), "go") +
		`","framework":"laravel","framework_version":"` + laravel.Version + `"}}}`
	if got != want {
		t.Errorf("got  %s\nwant %s", got, want)
	}
}

func TestWhatIsUnknownAboutAPageIsLeftOut(t *testing.T) {
	t.Parallel()
	client := newProject(t, nil)

	for name, test := range map[string]struct {
		page map[string]any
		want string
	}{
		"nothing sent":                  {nil, ``},
		"no address on the web":         {map[string]any{"url": "file:///etc/passwd"}, ``},
		"a page of nobody":              {map[string]any{"url": "https://app.test/none"}, `"page":{"path":"/none"},`},
		"a page without a function":     {map[string]any{"url": "https://app.test/about"}, `"page":{"path":"/about","route":{"name":"about","uri":"about"}},`},
		"the board's own page":          {map[string]any{"url": "https://app.test/feedback-board/feedback"}, `"page":{"path":"/feedback-board/feedback","route":{"name":"feedback-board.page","uri":"feedback-board/feedback"}},`},
		"a component without a file":    {map[string]any{"inertia": map[string]any{"component": "orders/none"}}, ``},
		"a component that is a folder":  {map[string]any{"inertia": map[string]any{"component": "orders"}}, ``},
		"a component outside the pages": {map[string]any{"inertia": map[string]any{"component": "../../../secret"}}, ``},
		"a component that is a list":    {map[string]any{"inertia": map[string]any{"component": []string{"orders/edit"}}}, ``},
	} {
		t.Run(name, func(t *testing.T) {
			if got := contextOf(t, client, test.page); !strings.HasPrefix(got, `{"v":1,`+test.want+`"app":`) {
				t.Errorf("got %s, want %s", got, test.want)
			}
		})
	}
}

func TestAnAppMayKeepThisToItself(t *testing.T) {
	t.Parallel()
	client := newProject(t, map[string]string{"FEEDBACK_BOARD_CONTEXT": "false"})

	if got := contextOf(t, client, map[string]any{"url": "https://app.test/orders/15/edit"}); got != "null" {
		t.Errorf("got %s", got)
	}
}

func TestAppVersion(t *testing.T) {
	for given, want := range map[string]string{
		" v1.4.0 ":              "v1.4.0",
		strings.Repeat("ص", 65): strings.Repeat("ص", 64),
	} {
		if got := pagecontext.AppVersion(given); got != want {
			t.Errorf("AppVersion(%q) = %q, want %q", given, got, want)
		}
	}
}
