package handlers

import (
	"strconv"

	"go.laravel.com/date"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/documents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

func (h Board) ShowTeam(r *web.Request) *web.Response {
	team, err := h.Team.Of(r, people.From(r))

	return answerOf(documents.Team(team), err)
}

type dueDate struct {
	DueOn *date.Date `json:"due_on"`
}

// earliestDueDate is there because a date input gives the year 26 for "26".
var earliestDueDate = date.Date{Year: 2000, Month: 1, Day: 1}

func (f *dueDate) Rules() validation.Rules {
	return validation.For(f, rule.Field(&f.DueOn, rule.Present, rule.AfterOrEqual(earliestDueDate)))
}

func (h Board) DueDate(r *web.Request) *web.Response {
	report, form, err := changeOf[dueDate](r)
	if err != nil {
		return web.Fail(err)
	}

	return h.changed(r, report.ID, reports.SetDueDate(r, report.ID, form.DueOn, people.From(r).Ref))
}

type labelSwitch struct {
	Label int64 `json:"label"`
	On    bool  `json:"on"`
}

func (f *labelSwitch) Rules() validation.Rules {
	return validation.For(f, rule.Field(&f.Label, rule.Required), rule.Field(&f.On, rule.Required))
}

func (h Board) Label(r *web.Request) *web.Response {
	report, form, err := changeOf[labelSwitch](r)
	if err != nil {
		return web.Fail(err)
	}
	put := reports.TakeLabelOff
	if form.On {
		put = reports.PutLabel
	}

	return h.changed(r, report.ID, put(r, report.ID, form.Label))
}

type memberSwitch struct {
	// Member is the key that the team gives a person.
	Member string `json:"member"`
	On     bool   `json:"on"`
}

func (f *memberSwitch) Rules() validation.Rules {
	return validation.For(f, rule.Field(&f.Member, rule.Required), rule.Field(&f.On, rule.Required))
}

func (h Board) Member(r *web.Request) *web.Response {
	report, form, err := changeOf[memberSwitch](r)
	if err != nil {
		return web.Fail(err)
	}
	developer := people.From(r)
	if form.On {
		err = h.Team.AddMember(r, report.ID, form.Member, developer)
	} else {
		err = reports.RemoveMember(r, report.ID, form.Member, developer.Ref)
	}

	return h.changed(r, report.ID, err)
}

// numberIn needs a route that takes only digits. A number that is too large becomes the largest one, which is no id.
func numberIn(r *web.Request, param string) int64 {
	number, _ := strconv.ParseInt(r.PathValue(param), 10, 64)

	return number
}
