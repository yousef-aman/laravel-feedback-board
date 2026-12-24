package feedbackboard_test

import (
	"net/url"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/laraveltest"
	"go.laravel.com/web"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// themeOfVisitor takes the theme from the address, as an app may take it from a cookie.
var themeOfVisitor = laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
	own := options.Middleware
	options.Middleware = func(m *laravel.Middleware, cfg *config.Config) {
		own(m, cfg)
		m.Web.Append(web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
			return next(r.WithContext(feedbackboard.WithTheme(r, r.URL.Query().Get("theme"))))
		}))
	}
})

func TestTheThemeOfOneRequest(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, themeOfVisitor, laraveltest.Env(map[string]string{"FEEDBACK_BOARD_THEME": "system"}))
	omar := client.ActingAs(testapp.CreateUser(t, client, testapp.User{IsDeveloper: true}))

	for asked, want := range map[string]struct{ theme, scheme string }{
		"dark":   {"dark", "dark"},
		"class":  {"class", "light"},
		"":       {"system", "light dark"},
		`x"><b>`: {"system", "light dark"},
	} {
		query := "?theme=" + url.QueryEscape(asked)
		omar.Get("/feedback-board/api/v1/config"+query).AssertOK().AssertJSONPath("data.theme", want.theme)
		omar.Get("/" + query).AssertOK().AssertSeeHTML(`"theme":"` + want.theme + `"`)
		for _, page := range []string{"/feedback-board/feedback", "/feedback-board/feedback/board"} {
			omar.Get(page+query).AssertOK().
				AssertMeta("color-scheme", want.scheme).
				AssertSeeHTML(`data-fb-theme="` + want.theme + `"`).
				AssertSeeHTML(`"theme":"` + want.theme + `"`)
		}
	}
}
