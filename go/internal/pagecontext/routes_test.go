package pagecontext_test

import (
	"cmp"
	"net/url"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/laraveltest"
	"go.laravel.com/routing"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/pagecontext"
)

// The board has to name the route that the app's own router picks, so every address is asked of both.
func TestFindAgreesWithTheRouter(t *testing.T) {
	const missing = "missing"
	var router *routing.Router
	answer := func(r *web.Request) *web.Response { return web.Text(r.Route().Name) }
	client := laraveltest.New(t, laravel.Options{
		Routes: laravel.Routes{Web: func(route *routing.Router, _ *config.Config) {
			router = route
			route.Get("/", answer).Name("home")
			route.Get("/orders", answer).Name("orders")
			route.Get("/orders/new", answer).Name("orders.new")
			route.Post("/orders/{order}", answer).Name("orders.update")
			route.Get("/orders/{order}", answer).Name("orders.show")
			route.Get("/orders/{order:number}/lines/{line?}", answer).Name("orders.lines")
			route.Get("/docs/{page...}", answer).Name("docs")
			route.Any("/hooks", answer).Name("hooks")
			route.Get("/language/{locale?}", answer).Name("language")
			route.Domain("{account}.example.com").Get("/", answer).Name("account")
			route.Domain("{account}.example.com").Get("/orders", answer).Name("account.orders")
			route.Domain("admin.example.com").Get("/", answer).Name("admin")
			route.Fallback(answer).Name(missing)
		}},
	}, laraveltest.Env(map[string]string{"DATABASE_URL": ""}))
	routes := pagecontext.NewRoutes(router.Routes)

	for address, want := range map[string]string{
		"https://app.test":                           "home",
		"https://app.test/?page=2":                   "home",
		"https://app.test/orders":                    "orders",
		"https://app.test:8443/orders/new":           "orders.new",
		"https://app.test/orders/15":                 "orders.show",
		"https://app.test/orders/%D8%B7%D9%84%D8%A8": "orders.show",
		"https://app.test/orders/a%2Fb":              "orders.show",
		"https://app.test/orders/15/lines":           "orders.lines",
		"https://app.test/orders/15/lines/3":         "orders.lines",
		"https://app.test/docs/guide/start":          "docs",
		"https://app.test/hooks":                     "hooks",
		"https://app.test/language":                  "language",
		"https://app.test/language/ar":               "language",
		"https://acme.example.com/":                  "account",
		"https://ACME.example.com/orders":            "account.orders",
		"https://admin.example.com/":                 "admin",
		"https://admin.example.com/orders":           "account.orders",
		"https://admin.example.com/hooks":            "hooks",
		"https://app.test/nothing/here":              missing,
		"https://a.b.example.com/nothing":            missing,
	} {
		location, err := url.Parse(address)
		if err != nil {
			t.Fatal(err)
		}
		location = location.JoinPath()
		if answered := client.Get(location.String()).Body; answered != want {
			t.Errorf("the router answers %s with %q, want %q", location, answered, want)
		}
		route, ok := routes.Find(location)
		if found := cmp.Or(route.Name, missing); found != want || ok != (want != missing) {
			t.Errorf("%s is the page of %q, want %q", location, found, want)
		}
	}
}
