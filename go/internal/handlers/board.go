package handlers

import (
	"errors"
	"strconv"

	"go.laravel.com/auth"
	"go.laravel.com/cache"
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

// Board is for developers. All of its routes need DevelopersOnly.
type Board struct {
	Documents     documents.ForDevelopers
	Team          reports.Team
	Comments      NewComment
	ReplyMaxChars int
	Texts         *texts.Catalog
}

// DevelopersOnly comes before the report is looked up, so that nobody else learns which ones there are.
func DevelopersOnly(r *web.Request, next web.Next) *web.Response {
	if err := auth.Allow(people.From(r).Developer); err != nil {
		return web.Fail(err)
	}

	return next(r)
}

func (h Board) Show(r *web.Request) *web.Response {
	return answerOf(h.Documents.Board(r, people.From(r).Ref))
}

type cardMove struct {
	Report int64         `json:"report"`
	Status models.Status `json:"status"`
	Shown  models.Status `json:"shown"`
	// Above and Below are the cards that it was dropped between.
	Above *int64 `json:"above"`
	Below *int64 `json:"below"`
}

func (f *cardMove) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Report, rule.Required),
		rule.Field(&f.Status, rule.Required, rule.In(models.Statuses...)),
		rule.Field(&f.Shown, rule.Required, rule.In(models.Statuses...)),
	)
}

func (h Board) Move(r *web.Request) *web.Response {
	form, err := r.Validate[cardMove]()
	if err != nil {
		return web.Fail(err)
	}
	developer := people.From(r).Ref
	err = reports.ChangeStatus(r, form.Report, reports.Move{
		To:    form.Status,
		Shown: form.Shown,
		Place: reports.Place{Above: form.Above, Below: form.Below},
	}, developer)
	refusal := h.refusalOf(r, err, form.Report, "agents.busy")
	if err != nil && refusal == nil {
		return web.Fail(err)
	}
	board, err := h.Documents.Board(r, developer)
	if err == nil && refusal != nil {
		refusal.Data = board

		return web.Fail(refusal)
	}

	return answerOf(board, err)
}

func (h Board) Report(r *web.Request) *web.Response {
	report, err := model.FromRoute[models.Report](r)
	if err != nil {
		return web.Fail(err)
	}

	return answerOf(h.Documents.Report(r, people.From(r).Ref, report))
}

type statusChange struct {
	Status models.Status `json:"status"`
	// Shown is the status on the screen of the developer.
	Shown models.Status `json:"shown"`
}

func (f *statusChange) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Status, rule.Required, rule.In(models.Statuses...)),
		rule.Field(&f.Shown, rule.Required, rule.In(models.Statuses...)),
	)
}

func (h Board) Status(r *web.Request) *web.Response {
	report, form, err := changeOf[statusChange](r)
	if err != nil {
		return web.Fail(err)
	}
	err = reports.ChangeStatus(r, report.ID, reports.Move{To: form.Status, Shown: form.Shown}, people.From(r).Ref)

	return h.changed(r, report.ID, err)
}

type priorityChange struct {
	Priority *models.Priority `json:"priority"`
}

func (f *priorityChange) Rules() validation.Rules {
	return validation.For(f, rule.Field(&f.Priority, rule.Present, rule.In(models.Priorities...)))
}

func (h Board) Priority(r *web.Request) *web.Response {
	report, form, err := changeOf[priorityChange](r)
	if err != nil {
		return web.Fail(err)
	}

	return h.changed(r, report.ID, reports.SetPriority(r, report.ID, form.Priority, people.From(r).Ref))
}

// assigneeChange is null for nobody. Developers take reports, and give none to others.
type assigneeChange struct {
	Assignee *string `json:"assignee"`
}

func (f *assigneeChange) Rules() validation.Rules {
	return validation.For(f, rule.Field(&f.Assignee, rule.Present, rule.In("me")))
}

func (h Board) Assignee(r *web.Request) *web.Response {
	report, form, err := changeOf[assigneeChange](r)
	if err != nil {
		return web.Fail(err)
	}
	developer := people.From(r).Ref
	var assignee models.UserRef
	if form.Assignee != nil {
		assignee = developer
	}

	return h.changed(r, report.ID, reports.Assign(r, report.ID, assignee, developer))
}

func changeOf[T any](r *web.Request) (models.Report, T, error) {
	var form T
	report, err := model.FromRoute[models.Report](r)
	if err != nil {
		return report, form, err
	}
	form, err = r.Validate[T]()

	return report, form, err
}

// changed shows the report as it is now, after a refused change too.
func (h Board) changed(r *web.Request, id int64, err error) *web.Response {
	refusal := h.refusalOf(r, err, id, "outcomes.busy")
	if err != nil && refusal == nil {
		return web.Fail(err)
	}
	document, err := h.current(r, id)
	if err == nil && refusal != nil {
		refusal.Data = document

		return web.Fail(refusal)
	}

	return answerOf(document, err)
}

func (h Board) current(r *web.Request, id int64) (*documents.DeveloperReport, error) {
	report, err := model.Find[models.Report](r, id)
	if err != nil {
		return nil, err
	}

	return h.Documents.Report(r, people.From(r).Ref, report)
}

// refusalOf is nil for an error that no screen has words for.
func (h Board) refusalOf(r *web.Request, err error, id int64, busy string) *api.Refusal {
	words := h.Texts.In(lang.Locale(r))
	if errors.Is(err, reports.ErrReopened) {
		return &api.Refusal{Code: "reopened", Message: words.Get("answer.move_refused", "id", strconv.FormatInt(id, 10))}
	}
	if errors.Is(err, reports.ErrPlanGone) {
		return &api.Refusal{Code: "gone", Message: h.planGone(r)}
	}
	if _, ok := errors.AsType[*cache.LockTimeoutError](err); ok {
		return &api.Refusal{Code: "busy", Message: words.Get(busy)}
	}
	if problem, ok := errors.AsType[reports.Problem](err); ok {
		code := codeOf(problem)

		return &api.Refusal{Code: code, Message: words.Get("outcomes." + code)}
	}

	return nil
}

func (h Board) planGone(r *web.Request) string {
	return h.Texts.In(lang.Locale(r)).Get("plan.gone")
}

func answerOf[T any](document T, err error) *web.Response {
	if err != nil {
		return web.Fail(err)
	}

	return api.Answer(document)
}
