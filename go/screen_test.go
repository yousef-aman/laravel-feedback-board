package feedbackboard_test

import (
	"encoding/json/jsontext"
	"strings"
	"testing"
	"testing/fstest"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/inertia"
	"go.laravel.com/laraveltest"
	"go.laravel.com/routing"
	"go.laravel.com/web"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// supportPage shows the board above "My reports", at /support for a template and at /inertia for a component.
var supportPage = laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
	options.Views = fstest.MapFS{
		"app.html": {Data: []byte(`<!doctype html><title>Acme</title>{{ .Body }}`)},
		"support.html": {Data: []byte(`<!doctype html><title>Support</title>
			{{ if .Board.Config }}<feedback-board-kanban class="fb-scope"><script type="application/json">{{ .Board.Config }}</script></feedback-board-kanban>{{ end }}
			{{ if .Reports.Config }}<feedback-board-reports class="fb-scope"><script type="application/json">{{ .Reports.Config }}</script></feedback-board-reports>{{ end }}
			<script type="module" src="{{ .Reports.Script }}"></script>`)},
	}
	own := options.Middleware
	options.Middleware = func(m *laravel.Middleware, cfg *config.Config) {
		own(m, cfg)
		m.Web.Append(inertia.Middleware{Share: func(*web.Request) (inertia.Props, error) {
			return inertia.Props{"feedbackBoard": inertia.Lazy(feedbackboard.Button)}, nil
		}})
	}
	options.Routes.Web = func(route *routing.Router, _ *config.Config) {
		show := func(render func(board, reports feedbackboard.Screen) *web.Response) web.Handler {
			return func(r *web.Request) *web.Response {
				board, err := feedbackboard.BoardScreen(r)
				if err != nil {
					return web.Fail(err)
				}
				reports, err := feedbackboard.ReportsScreen(r)
				if err != nil {
					return web.Fail(err)
				}

				return render(board, reports)
			}
		}
		route.Get("/support", show(func(board, reports feedbackboard.Screen) *web.Response {
			return web.View("support", map[string]any{"Board": board, "Reports": reports})
		}))
		route.Get("/inertia", show(func(board, reports feedbackboard.Screen) *web.Response {
			return inertia.Render("Support", inertia.Props{"board": board, "reports": reports})
		}))
	}
})

func TestTheScreensInAComponentOfTheApp(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, supportPage)
	document := func(client *laraveltest.Client, page string) jsontext.Value {
		return jsontext.Value(testapp.Document(t, client.Get("/feedback-board/feedback"+page).AssertOK()))
	}
	button := func(client *laraveltest.Client) any {
		return client.Get("/feedback-board/api/v1/config").AssertOK().JSON[map[string]any]()["data"]
	}
	lena := testapp.CreateUser(t, client, testapp.User{})
	follower := testapp.CreateUser(t, client, testapp.User{CannotReport: true})
	testapp.CreateReport(t, client, follower, models.Report{})

	omar := client.ActingAs(testapp.CreateUser(t, client, testapp.User{IsDeveloper: true}))
	page := omar.Get("/inertia").AssertOK().
		AssertProp("board.config", document(omar, "/board")).
		AssertProp("reports.config", document(omar, "")).
		AssertProp("feedbackBoard", button(omar))
	for _, screen := range []string{"board", "reports"} {
		if script := page.Prop[string](screen + ".script"); !strings.HasPrefix(script, "http://example.com/vendor/feedback-board/screens.js?id=") {
			t.Errorf("the script of %s is %s", screen, script)
		}
	}

	for name, user := range map[string]*testapp.User{"a reporter": lena, "someone who only follows old reports": follower} {
		t.Run(name, func(t *testing.T) {
			as := client.ActingAs(user)
			as.Get("/inertia").AssertOK().
				AssertProp("board.config", nil).
				AssertProp("reports.config", document(as, "")).
				AssertProp("feedbackBoard", button(as))
		})
	}

	nobody := client.ActingAs(testapp.CreateUser(t, client, testapp.User{CannotReport: true}))
	for name, client := range map[string]*laraveltest.Client{"someone with nothing here": nobody, "a guest": client} {
		t.Run(name, func(t *testing.T) {
			client.Get("/inertia").AssertOK().
				AssertProp("board.config", nil).
				AssertProp("reports.config", nil).
				AssertProp("feedbackBoard", nil)
		})
	}
}

func TestTheScreensInATemplateOfTheApp(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, supportPage)
	const board, reports = "<feedback-board-kanban", "<feedback-board-reports"

	client.Get("/support").AssertOK().AssertDontSeeHTML(board).AssertDontSeeHTML(reports)

	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))
	page := lena.Get("/support").AssertOK().AssertDontSeeHTML(board).AssertSeeHTML(reports)
	if got, want := testapp.Document(t, page), testapp.Document(t, lena.Get("/feedback-board/feedback")); got != want {
		t.Errorf("the screen starts from\n%s\nwant\n%s", got, want)
	}
}
