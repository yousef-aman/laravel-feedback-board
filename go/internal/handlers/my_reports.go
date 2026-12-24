package handlers

import (
	"errors"
	"net/http"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/lang"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/documents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

// MyReports is what people do with the reports that they sent.
type MyReports struct {
	Comments NewComment
	Texts    *texts.Catalog
}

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

type sentReply struct {
	CommentID int64                     `json:"comment_id"`
	Report    *documents.ReporterReport `json:"report"`
}

func (h MyReports) Reply(r *web.Request) *web.Response {
	report, err := ownReport(r)
	if err != nil {
		return web.Fail(err)
	}
	comment, err := h.Comments.Store(r, report, models.RoleReporter)
	if err != nil {
		return web.Fail(err)
	}
	document, err := readAgain(r, report)
	if err != nil {
		return web.Fail(err)
	}

	return api.Answer(sentReply{CommentID: comment.ID, Report: document}).WithStatus(http.StatusCreated)
}

type verdict struct {
	Fixed   bool      `json:"fixed"`
	AskedAt time.Time `json:"asked_at"`
	Note    string    `json:"note"`
}

func (f *verdict) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Fixed, rule.Required),
		rule.Field(&f.AskedAt, rule.Required),
		rule.Field(&f.Note, api.Text, rule.Max(maxTextLength)),
	)
}

// Answer takes what the reporter says to "Did this fix the problem?".
func (h MyReports) Answer(r *web.Request) *web.Response {
	report, err := ownReport(r)
	if err != nil {
		return web.Fail(err)
	}
	form, err := r.Validate[verdict]()
	if err != nil {
		return web.Fail(err)
	}

	err = reports.Answer(r, report.ID, reports.Verdict(form))
	late := errors.Is(err, reports.ErrLate)
	if err != nil && !late {
		return web.Fail(err)
	}
	document, err := readAgain(r, report)
	if err != nil {
		return web.Fail(err)
	}
	if late {
		return web.Fail(&api.Refusal{Code: "late", Message: h.Texts.In(lang.Locale(r)).Get("answer.late"), Data: document})
	}

	return api.Answer(document)
}

// readAgain is for a report that has changed since it was read.
func readAgain(r *web.Request, report models.Report) (*documents.ReporterReport, error) {
	report, err := model.Find[models.Report](r, report.ID)
	if err != nil {
		return nil, err
	}

	return documents.ReadReport(r, report)
}

// ownReport is for what the reporter alone may do. Developers do the same on the board.
func ownReport(r *web.Request) (models.Report, error) {
	report, err := model.FromRoute[models.Report](r)
	if err != nil {
		return report, err
	}

	return report, auth.Allow(report.Reporter == people.From(r).Ref)
}
