package people_test

import (
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/laraveltest"
	"go.laravel.com/routing"
	"go.laravel.com/web"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// membersSignIn is for an app whose board belongs to another user type.
func membersSignIn(show web.Handler) laraveltest.Option {
	return laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Middleware = func(m *laravel.Middleware, _ *config.Config) { m.Web.Append(auth.Session[Member]{}) }
		own := options.Routes.Web
		options.Routes.Web = func(route *routing.Router, cfg *config.Config) {
			own(route, cfg)
			route.Get("/screens", show)
		}
	})
}

func TestSomeoneOfAnotherUserType(t *testing.T) {
	t.Parallel()
	var screens []feedbackboard.Screen
	var button any
	client := testapp.New(t, withMembers, membersSignIn(func(r *web.Request) *web.Response {
		for _, screen := range []func() (feedbackboard.Screen, error){
			func() (feedbackboard.Screen, error) { return feedbackboard.ReportsScreen(r) },
			func() (feedbackboard.Screen, error) { return feedbackboard.BoardScreen(r) },
		} {
			shown, err := screen()
			if err != nil {
				return web.Fail(err)
			}
			screens = append(screens, shown)
		}
		var err error
		if button, err = feedbackboard.Button(r); err != nil {
			return web.Fail(err)
		}

		return web.Text("Hello " + auth.ID(r))
	}))
	// Their key can be that of a user who has reports.
	testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})
	member := &Member{Name: "Yara"}
	yara := client.ActingAs(member)

	if body := yara.Get("/").AssertOK().Body; body != "<!doctype html><title>Home</title>" {
		t.Errorf("the page is\n%s\nwant it without a button", body)
	}
	yara.Get("/screens").AssertOK().AssertSee("Hello " + member.AuthIdentifier())
	if len(screens) != 2 || screens[0].Config != nil || screens[1].Config != nil || button != nil {
		t.Errorf("the screens are %+v and the button is %v, want nothing in them", screens, button)
	}
	for _, page := range []string{"/feedback-board/feedback", "/feedback-board/feedback/board", "/feedback-board/attachments/1", "/feedback-board/prepared-replies/1/image"} {
		yara.Get(page).AssertRedirect("/login")
	}
	for _, path := range []string{"config", "reports", "reports/1", "board", "board/reports/1"} {
		yara.GetJSON("/feedback-board/api/v1/" + path).AssertUnauthorized()
	}
}
