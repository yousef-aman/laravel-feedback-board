package handlers

import (
	"errors"
	"net/http"

	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/documents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

type label struct {
	Name  string       `json:"name"`
	Color models.Color `json:"color"`
}

func (f *label) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Name, rule.Required, api.Text, rule.Max(50)),
		rule.Field(&f.Color, rule.Required, rule.In(models.Colors...)),
	)
}

type labelCreated struct {
	ID     int64             `json:"id"`
	Labels []documents.Label `json:"labels"`
}

func (h Board) AddLabel(r *web.Request) *web.Response {
	form, err := r.Validate[label]()
	if err != nil {
		return web.Fail(err)
	}
	added, err := reports.AddLabel(r, form.Name, form.Color)
	if err != nil {
		return web.Fail(err)
	}
	labels, err := documents.Labels(r)
	if err != nil {
		return web.Fail(err)
	}

	return api.Answer(labelCreated{ID: added.ID, Labels: labels}).WithStatus(http.StatusCreated)
}

func (h Board) ChangeLabel(r *web.Request) *web.Response {
	form, err := r.Validate[label]()
	if err != nil {
		return web.Fail(err)
	}
	err = reports.ChangeLabel(r, numberIn(r, "label"), form.Name, form.Color)
	gone := errors.Is(err, reports.ErrPlanGone)
	if err != nil && !gone {
		return web.Fail(err)
	}
	labels, err := documents.Labels(r)
	if err == nil && gone {
		return web.Fail(&api.Refusal{Code: "gone", Message: h.planGone(r), Data: labels})
	}

	return answerOf(labels, err)
}

// DeleteLabel is no error when somebody else has deleted it already.
func (h Board) DeleteLabel(r *web.Request) *web.Response {
	if err := reports.DeleteLabel(r, numberIn(r, "label")); err != nil {
		return web.Fail(err)
	}

	return answerOf(documents.Labels(r))
}
