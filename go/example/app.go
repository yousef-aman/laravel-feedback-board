package main

import (
	"embed"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/routing"
	"go.laravel.com/web"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
)

//go:embed home.html
var views embed.FS

func options(env *config.Env) laravel.Options {
	return laravel.Options{
		Env:        env,
		Packages:   []laravel.Package{feedbackboard.New[User]()},
		Drivers:    []db.Driver{sqlite.Driver},
		Migrations: []db.Migration{{Name: "2026_01_01_000000_create_users_table", Run: createUsersTable}},
		Seeders:    []laravel.Seeder{{Name: "users", Run: seedUsers}},
		Views:      views,
		Middleware: func(m *laravel.Middleware, _ *config.Config) {
			m.Web.Append(auth.Session[User]{}, web.MiddlewareFunc(inChosenLanguage))
		},
		Routes: laravel.Routes{
			Web: func(route *routing.Router, _ *config.Config) {
				// The board sends a visitor who isn't signed in to the route with the name login.
				route.View("/", "home", nil).Name("login")
				route.Post("/sign-in/{user}", signIn).Name("sign-in")
				route.Post("/sign-out", signOut).Name("sign-out")
				route.Get("/language/{locale}", chooseLanguage).Where("locale", routing.In("en", "ar")).Name("language")
				// Your own app has this file in its public folder.
				route.Get("/favicon.ico", func(*web.Request) *web.Response { return web.NoContent() })
			},
		},
	}
}
