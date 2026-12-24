package launcher_test

import (
	"encoding/json/jsontext"
	"strings"
	"testing"
	"testing/fstest"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/inertia"
	"go.laravel.com/laraveltest"
	"go.laravel.com/vite"
	"go.laravel.com/web"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

const (
	button = `<feedback-board-button class="fb-scope" data-form="http://example.com/vendor/feedback-board/form.js?id=`
	script = `<script type="module" src="http://example.com/vendor/feedback-board/button.js?id=`
)

// layout replaces the page that prints the button.
func layout(html string) laraveltest.Option {
	return laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Views = fstest.MapFS{"home.html": {Data: []byte(html)}}
	})
}

// middleware adds to what the app runs in every web request.
func middleware(added web.Middleware) laraveltest.Option {
	return laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		own := options.Middleware
		options.Middleware = func(m *laravel.Middleware, cfg *config.Config) {
			own(m, cfg)
			m.Web.Append(added)
		}
	})
}

func TestTheButtonBringsItsDocument(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))

	page := lena.Get("/").AssertOK().
		AssertSeeHTML(button).
		AssertSeeHTML(`data-config="http://example.com/feedback-board/api/v1/config?lang=en"`).
		AssertSeeHTML(script)

	document := jsontext.Value(testapp.Document(t, page))
	lena.Get("/feedback-board/api/v1/config?lang=en").AssertOK().AssertExactJSON(map[string]any{"data": document})
}

func TestVisitorsWithoutAccessSeeNoButton(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	nobody := testapp.CreateUser(t, client, testapp.User{CannotReport: true})

	client.Get("/").AssertOK().AssertDontSeeHTML("feedback-board")
	client.ActingAs(nobody).Get("/").AssertOK().AssertDontSeeHTML("feedback-board")

	testapp.CreateReport(t, client, nobody, models.Report{})
	client.ActingAs(nobody).Get("/").AssertOK().AssertSeeHTML(button).AssertSeeHTML(`"access":"reports"`)
}

func TestAnInertiaAppHasTheButtonBeforeTheSignIn(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, middleware(inertia.Middleware{}))

	client.Get("/").AssertOK().
		AssertSeeHTML(button).
		AssertSeeHTML(`data-config="http://example.com/feedback-board/api/v1/config?lang=en"`).
		AssertSeeHTML(script).
		AssertDontSeeHTML("application/json")
}

func TestTwoButtonsShareAScript(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, layout(`<nav>{{ feedbackBoard }}</nav><footer>{{ feedbackBoard }}</footer>`))
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))

	// The second visit shows that a page remembers nothing of the one before.
	for range 2 {
		page := lena.Get("/").AssertOK().Body
		if buttons, scripts := strings.Count(page, button), strings.Count(page, script); buttons != 2 || scripts != 1 {
			t.Errorf("the page has %d buttons and %d scripts, want 2 and 1", buttons, scripts)
		}
	}
}

func TestTheScriptHasTheNonceOfThePage(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, middleware(web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		return next(r.WithContext(vite.WithCSPNonce(r.Context(), "n0nce")))
	})))
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))

	lena.Get("/").AssertOK().AssertSeeHTML(` nonce="n0nce"></script>`)
}

func TestTheButtonSpeaksTheLanguageOfThePage(t *testing.T) {
	t.Parallel()
	client := testapp.New(t,
		laraveltest.Env(map[string]string{"APP_LOCALE": "ar"}),
		testapp.Configure(func(cfg *feedbackboard.Config) {
			cfg.Texts = fstest.MapFS{"ar.json": {Data: []byte(`{"launcher":"</script>أخبرنا"}`)}}
		}),
	)
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))

	page := lena.Get("/").AssertOK().AssertSeeHTML("config?lang=ar")
	if form := testapp.Document(t, page); !strings.Contains(form, `"dir":"rtl"`) || !strings.Contains(form, `\u003c/script\u003eأخبرنا`) {
		t.Errorf("the button starts from %s", form)
	}
}
