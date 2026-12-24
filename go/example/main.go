// Command example is a small app with the feedback board on its page:
//
//	go run ./example
//
// Then open http://127.0.0.1:8000. SERVER_PORT changes the port. The data stays
// in the folder feedback-board-example, inside the one for temporary files, and
// the mails that it sends are in its output.
//
// An app of yours needs four things of it: FeedbackPerson in user.go, the
// package in options, {{ feedbackBoard }} in home.html, and a route with the
// name login.
package main

import (
	"context"
	"fmt"
	"os"
	"path/filepath"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/console"
	"go.laravel.com/crypt"
)

func main() {
	if err := run(context.Background()); err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
}

func run(ctx context.Context) error {
	folder := filepath.Join(os.TempDir(), "feedback-board-example")
	if err := os.MkdirAll(folder, 0o700); err != nil {
		return err
	}
	app, err := laravel.New(options(environment(folder)))
	if err != nil {
		return err
	}
	defer app.Close()

	if err := app.Call(ctx, console.New(nil, os.Stdout, os.Stderr), "migrate", "--force", "--seed"); err != nil {
		return err
	}

	return app.Run(ctx)
}

// environment is what your own app has in its .env file.
func environment(folder string) *config.Env {
	env := config.ReadEnv(folder)

	return env.With(map[string]string{
		"APP_NAME":      "Acme",
		"APP_ENV":       "local",
		"APP_KEY":       crypt.GenerateKey(crypt.AES256CBC),
		"APP_BASE_PATH": folder,
		"APP_URL":       "http://localhost:" + env.String("SERVER_PORT", "8000"),
		"DATABASE_URL":  "sqlite://" + filepath.Join(folder, "database.sqlite"),

		// Without a mail server, the mails are in the log.
		"FEEDBACK_BOARD_DEVELOPER_EMAIL": "omar@example.com",
	})
}
