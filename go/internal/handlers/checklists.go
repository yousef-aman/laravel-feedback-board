package handlers

import (
	"context"
	"net/http"

	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

const maxTaskLength = 500

type checklistTitle struct {
	Title string `json:"title"`
}

func (f *checklistTitle) Rules() validation.Rules {
	return validation.For(f, rule.Field(&f.Title, rule.Required, api.Text, rule.Max(120)))
}

func (h Board) AddChecklist(r *web.Request) *web.Response {
	report, form, err := changeOf[checklistTitle](r)
	if err != nil {
		return web.Fail(err)
	}

	return h.added(r, report.ID, reports.AddChecklist(r, report.ID, form.Title))
}

func (h Board) RenameChecklist(r *web.Request) *web.Response {
	report, form, err := changeOf[checklistTitle](r)
	if err != nil {
		return web.Fail(err)
	}

	return h.changed(r, report.ID, reports.RenameChecklist(r, report.ID, numberIn(r, "checklist"), form.Title))
}

func (h Board) DeleteChecklist(r *web.Request) *web.Response {
	return h.remove(r, "checklist", reports.DeleteChecklist)
}

type newTask struct {
	Text string `json:"text"`
}

func (f *newTask) Rules() validation.Rules {
	return validation.For(f, rule.Field(&f.Text, rule.Required, api.Text, rule.Max(maxTaskLength)))
}

func (h Board) AddTask(r *web.Request) *web.Response {
	report, form, err := changeOf[newTask](r)
	if err != nil {
		return web.Fail(err)
	}

	return h.added(r, report.ID, reports.AddTask(r, report.ID, numberIn(r, "checklist"), form.Text))
}

type taskChange struct {
	Text validation.Sometimes[string] `json:"text"`
	Done validation.Sometimes[bool]   `json:"done"`
}

func (f *taskChange) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Text, rule.Required, api.Text, rule.Max(maxTaskLength)),
		rule.Field(&f.Done, rule.Required),
	)
}

func (h Board) ChangeTask(r *web.Request) *web.Response {
	report, form, err := changeOf[taskChange](r)
	if err != nil {
		return web.Fail(err)
	}
	err = reports.ChangeTask(r, report.ID, numberIn(r, "task"), db.Values{"text": form.Text, "done": form.Done})

	return h.changed(r, report.ID, err)
}

type taskMove struct {
	Checklist int64 `json:"checklist"`
	// Above and Below are the tasks that it was dropped between.
	Above *int64 `json:"above"`
	Below *int64 `json:"below"`
}

func (f *taskMove) Rules() validation.Rules {
	return validation.For(f, rule.Field(&f.Checklist, rule.Required))
}

func (h Board) MoveTask(r *web.Request) *web.Response {
	report, form, err := changeOf[taskMove](r)
	if err != nil {
		return web.Fail(err)
	}
	place := reports.Place{Above: form.Above, Below: form.Below}

	return h.changed(r, report.ID, reports.MoveTask(r, report.ID, numberIn(r, "task"), form.Checklist, place))
}

func (h Board) DeleteTask(r *web.Request) *web.Response {
	return h.remove(r, "task", reports.DeleteTask)
}

func (h Board) remove(r *web.Request, param string, remove func(ctx context.Context, report, id int64) error) *web.Response {
	report, err := model.FromRoute[models.Report](r)
	if err != nil {
		return web.Fail(err)
	}

	return h.changed(r, report.ID, remove(r, report.ID, numberIn(r, param)))
}

func (h Board) added(r *web.Request, id int64, err error) *web.Response {
	if err != nil {
		return h.changed(r, id, err)
	}
	document, err := h.current(r, id)
	if err != nil {
		return web.Fail(err)
	}

	return api.Answer(document).WithStatus(http.StatusCreated)
}
