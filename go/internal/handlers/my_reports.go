package handlers

import (
	"go.laravel.com/auth"
	"go.laravel.com/model"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/documents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

// MyReports shows people the reports that they sent.
type MyReports struct{}

func (MyReports) Index(r *web.Request) *web.Response {
	person := people.From(r)
	access, err := reports.AccessOf(r, &person)
	if err != nil {
		return web.Fail(err)
	}
	if err := auth.Allow(access != ""); err != nil {
		return web.Fail(err)
	}
	rows, err := documents.ReportsOf(r, person.Ref)
	if err != nil {
		return web.Fail(err)
	}

	return api.Answer(rows)
}

func (MyReports) Show(r *web.Request) *web.Response {
	report, err := ownReport(r)
	if err != nil {
		return web.Fail(err)
	}
	document, err := documents.ReadReport(r, report)
	if err != nil {
		return web.Fail(err)
	}

	return api.Answer(document)
}

// ownReport is for what the reporter alone may do. Developers do the same on the board.
func ownReport(r *web.Request) (models.Report, error) {
	report, err := model.FromRoute[models.Report](r)
	if err != nil {
		return report, err
	}

	return report, auth.Allow(report.Reporter == people.From(r).Ref)
}
