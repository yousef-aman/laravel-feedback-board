package main

import (
	"testing"

	"go.laravel.com/laraveltest"
)

func TestTheTwoAccounts(t *testing.T) {
	client := laraveltest.New(t, options(environment(t.TempDir())), laraveltest.Env(map[string]string{"DATABASE_URL": "sqlite::memory:"}), laraveltest.RefreshDatabase)
	client.Command("db:seed").AssertSuccessful()
	const button, mine, board = "<feedback-board-button", "/feedback-board/feedback", "/feedback-board/feedback/board"

	client.Get("/").AssertOK().AssertDontSeeHTML(button)
	client.WithoutRedirects().Get(mine).AssertRedirectToRoute("login")

	client.Post("/sign-in/1", nil).AssertSee("Lena Hoffmann").AssertSeeHTML(button)
	client.Get(mine).AssertOK()
	client.Get(board).AssertForbidden()

	client.Get("/language/ar").AssertSeeHTML(`dir="rtl"`)
	client.Get(mine).AssertTitle("بلاغاتي")

	client.Post("/sign-out", nil).AssertOK().AssertDontSeeHTML(button)
	client.Post("/sign-in/2", nil).AssertSee("Omar Haddad")
	client.Get(board).AssertOK()
}
