package handlers

import (
	"net/http"

	"go.laravel.com/lang"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/pin"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/screens"
)

type Pages struct {
	Documents *screens.Documents
}

func (h Pages) Config(r *web.Request) *web.Response {
	ctx := r.Context()
	// The page that asks says its language, as it has no pin yet.
	if locale := r.URL.Query().Get("lang"); pin.IsLocale(locale) {
		ctx = lang.WithLocale(ctx, locale)
	}
	person := people.From(r)
	form, err := h.Documents.Form(ctx, &person)
	if err != nil {
		return web.Fail(err)
	}

	return api.Answer(form)
}

func (h Pages) Reports(r *web.Request) *web.Response {
	reports, err := h.Documents.Reports(r, people.From(r))
	if err != nil {
		return web.Fail(err)
	}
	if reports == nil {
		return web.Abort(http.StatusForbidden)
	}

	return page(pageData{Screen: reports.Screen, Reports: reports})
}

func (h Pages) Board(r *web.Request) *web.Response {
	board, err := h.Documents.Board(r, people.From(r))
	if err != nil {
		return web.Fail(err)
	}
	if board == nil {
		return web.Abort(http.StatusForbidden)
	}

	return page(pageData{Screen: board.Screen, Board: board})
}

type pageData struct {
	ColorScheme string
	Screen      screens.Screen
	Reports     *screens.Reports
	Board       *screens.Board
}

func page(data pageData) *web.Response {
	data.ColorScheme = colorScheme(data.Screen.Theme)

	return web.View(links.Name+"::page", data)
}

// A page of the package has no element with the class dark around it, so the theme "class" is light there.
func colorScheme(theme string) string {
	switch theme {
	case "dark":
		return "dark"
	case "system":
		return "light dark"
	default:
		return "light"
	}
}
