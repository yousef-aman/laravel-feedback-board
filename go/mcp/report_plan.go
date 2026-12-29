package mcp

import (
	"context"

	"go.laravel.com/date"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// reportPlan is how the developers mean to work on a report. An agent isn't told who works on it.
type reportPlan struct {
	Labels     []string    `json:"labels,omitempty"`
	DueOn      *date.Date  `json:"due_on,omitempty"`
	Checklists []checklist `json:"checklists,omitempty"`
}

type checklist struct {
	Title string `json:"title"`
	Tasks []task `json:"tasks"`
}

type task struct {
	Text string `json:"text"`
	Done bool   `json:"done"`
}

func planOf(ctx context.Context, report models.Report) (reportPlan, error) {
	plan := reportPlan{DueOn: report.DueOn}
	var err error
	plan.Labels, err = model.Related[models.Label](&report).OrderBy("id").Pluck[string](ctx, "name")
	if err != nil {
		return plan, err
	}
	lists, err := model.Related[models.Checklist](&report).Scope(models.WithTasks).Get(ctx)
	if err != nil {
		return plan, err
	}
	for _, list := range lists {
		shown := checklist{Title: list.Title, Tasks: make([]task, len(list.Tasks))}
		for i, found := range list.Tasks {
			shown.Tasks[i] = task{Text: found.Text, Done: found.Done}
		}
		plan.Checklists = append(plan.Checklists, shown)
	}

	return plan, nil
}
