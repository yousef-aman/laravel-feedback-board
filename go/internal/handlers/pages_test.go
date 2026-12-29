package handlers_test

import (
	"net/http"
	"net/url"
	"reflect"
	"strings"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/laraveltest"
	"go.laravel.com/vite"
	"go.laravel.com/web"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

const (
	myReportsPath = boardPath + "/feedback"
	kanbanPath    = boardPath + "/feedback/board"
	configPath    = boardPath + "/api/v1/config"
)

func TestWhoMayOpenThePages(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	follower := testapp.CreateUser(t, client, testapp.User{Email: "follower@example.test", CannotReport: true})
	testapp.CreateReport(t, client, follower, models.Report{})

	client.WithoutRedirects().Get(myReportsPath).AssertRedirectToRoute("login")
	client.WithoutRedirects().Get(kanbanPath).AssertRedirectToRoute("login")

	for name, test := range map[string]struct {
		user      *testapp.User
		myReports int
		kanban    int
	}{
		"a reporter":                              {testapp.CreateUser(t, client, testapp.User{}), http.StatusOK, http.StatusForbidden},
		"someone who only follows old reports":    {follower, http.StatusOK, http.StatusForbidden},
		"someone with nothing here":               {testapp.CreateUser(t, client, testapp.User{CannotReport: true}), http.StatusForbidden, http.StatusForbidden},
		"a developer":                             {testapp.CreateUser(t, client, testapp.User{IsDeveloper: true}), http.StatusOK, http.StatusOK},
		"a developer who reports nothing himself": {testapp.CreateUser(t, client, testapp.User{IsDeveloper: true, CannotReport: true}), http.StatusForbidden, http.StatusOK},
	} {
		t.Run(name, func(t *testing.T) {
			as := client.ActingAs(test.user)
			as.Get(myReportsPath).AssertStatus(test.myReports).AssertHeader("Cache-Control", "no-store, private")
			as.Get(kanbanPath).AssertStatus(test.kanban).AssertHeader("Cache-Control", "no-store, private")
		})
	}
}

// withNonce is a host with a strict policy for its scripts and styles.
var withNonce = laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
	auth := options.Middleware
	options.Middleware = func(m *laravel.Middleware, cfg *config.Config) {
		auth(m, cfg)
		m.Web.Append(web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
			return next(r.WithContext(vite.WithCSPNonce(r.Context(), "n0nce")))
		}))
	}
})

func TestThePageAroundAScreen(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	omar := client.ActingAs(testapp.CreateUser(t, client, testapp.User{IsDeveloper: true}))

	omar.Get(myReportsPath).AssertOK().
		AssertTitle("My reports").
		AssertMeta("color-scheme", "light").
		AssertSeeHTML(`<html lang="en" dir="ltr">`).
		AssertSeeHTML(`<feedback-board-reports class="fb-scope" standalone>`).
		AssertSeeHTML(`href="http://example.com/vendor/feedback-board/feedback-board.css?id=`).
		AssertSeeHTML(`<script type="module" src="http://example.com/vendor/feedback-board/screens.js?id=`).
		AssertDontSeeHTML("nonce")
	omar.Get(kanbanPath).AssertOK().
		AssertTitle("Feedback board").
		AssertSeeHTML(`<feedback-board-kanban class="fb-scope" standalone>`)
}

func TestThePageInAnotherLanguageAndTheme(t *testing.T) {
	t.Parallel()
	for theme, scheme := range map[string]string{"class": "light", "system": "light dark", "light": "light", "dark": "dark"} {
		client := testapp.New(t, withNonce, laraveltest.Env(map[string]string{"APP_LOCALE": "ar_SA", "FEEDBACK_BOARD_THEME": theme}))
		omar := client.ActingAs(testapp.CreateUser(t, client, testapp.User{IsDeveloper: true}))

		for _, page := range []string{myReportsPath, kanbanPath} {
			res := omar.Get(page).AssertOK().
				AssertMeta("color-scheme", scheme).
				AssertSeeHTML(`<html lang="ar-SA" dir="rtl">`).
				AssertSeeHTML(`data-fb-theme="` + theme + `"`)
			if count := strings.Count(res.Body, `nonce="n0nce"`); count != 2 {
				t.Errorf("%s has the nonce %d times, want it on the stylesheet and the script", page, count)
			}
		}
	}
}

func TestThePageTakesTheTokenOfItsForms(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{})).WithHeader("Sec-Fetch-Site", "")

	_, rest, found := strings.Cut(lena.Get(myReportsPath).AssertOK().Body, `<meta name="csrf-token" content="`)
	token, _, _ := strings.Cut(rest, `"`)
	if !found || token == "" {
		t.Fatal("the page has no token")
	}

	lena.PostJSON(reportsPath, body(nil)).AssertForbidden()
	lena.WithHeader("X-CSRF-TOKEN", token).PostJSON(reportsPath, body(nil)).AssertCreated()
}

func TestTheButtonAsksForItsDocument(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))
	nobody := client.ActingAs(testapp.CreateUser(t, client, testapp.User{CannotReport: true}))

	client.WithHeader("Accept", "text/html").Get(configPath).AssertUnauthorized().AssertExactJSON(map[string]any{"message": "Unauthenticated."})
	nobody.Get(configPath).AssertOK().AssertExactJSON(map[string]any{"data": nil})
	lena.Get(configPath).AssertOK().AssertJSONPath("data.access", "form").AssertHeader("Cache-Control", "no-store, private")

	lena.Get(configPath+"?lang=ar").AssertOK().
		AssertJSONPath("data.dir", "rtl").
		AssertJSONPath("data.strings.submit", "إرسال البلاغ").
		AssertJSONPathWhere("data.urls.reports", func(address string) bool { return strings.Contains(address, "?locale=ar&user=") })
	for _, locale := range []string{"", "../../ar", strings.Repeat("a", 36)} {
		lena.Get(configPath+"?lang="+url.QueryEscape(locale)).AssertOK().AssertJSONPath("data.strings.close", "Close")
	}
}

func TestNothingInTheSettingsEndsAScript(t *testing.T) {
	t.Parallel()
	const name = `</script><script>alert("1")</script>`
	client := testapp.New(t,
		laraveltest.Env(map[string]string{"APP_NAME": name}),
		testapp.Configure(func(cfg *feedbackboard.Config) {
			cfg.Texts = texts(`{"board":{"my_reports":"</title></script><b>'\"&\u2028"}}`)
		}),
	)
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))

	res := lena.Get(myReportsPath).AssertOK().AssertDontSeeHTML("<b>").AssertDontSeeHTML(`<script>alert`)

	var screen struct {
		App     struct{ Name string }
		Strings struct {
			Board struct {
				MyReports string `json:"my_reports"`
			}
		}
	}
	decode(t, testapp.Document(t, res), &screen)
	if screen.App.Name != name || screen.Strings.Board.MyReports != "</title></script><b>'\"&\u2028" {
		t.Errorf("the screen reads %+v", screen)
	}
}

func TestTheEditorIsTheSameOnEveryScreen(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, laraveltest.Env(map[string]string{"APP_LOCALE": "ar"}))
	omar := client.ActingAs(testapp.CreateUser(t, client, testapp.User{IsDeveloper: true}))
	type screen struct {
		Editor struct {
			URL     string
			Strings map[string]string
		}
		Planning bool
	}
	var button struct{ Data screen }
	var reports, board screen
	decode(t, omar.Get(configPath).AssertOK().Body, &button)
	decode(t, testapp.Document(t, omar.Get(myReportsPath).AssertOK()), &reports)
	decode(t, testapp.Document(t, omar.Get(kanbanPath).AssertOK()), &board)

	if !reflect.DeepEqual(button.Data.Editor, board.Editor) || !reflect.DeepEqual(reports.Editor, board.Editor) || !board.Planning {
		t.Errorf("the editors are %+v, %+v and %+v", button.Data.Editor, reports.Editor, board.Editor)
	}
	if board.Editor.Strings["bold"] != "عريض" || len(board.Editor.Strings) != 12 {
		t.Errorf("the editor says %v", board.Editor.Strings)
	}
	client.Get(strings.TrimPrefix(board.Editor.URL, "http://example.com")).AssertOK().AssertHeader("Content-Type", "text/javascript; charset=utf-8")
}

func TestSomeoneWhoOnlyFollowsOldReportsGetsNoFormWithAnEditor(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	follower := testapp.CreateUser(t, client, testapp.User{CannotReport: true})
	testapp.CreateReport(t, client, follower, models.Report{})

	client.ActingAs(follower).Get(configPath).AssertOK().AssertJSONPath("data.access", "reports").AssertJSONMissingPath("data.editor")
}
