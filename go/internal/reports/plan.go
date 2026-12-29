package reports

import (
	"context"
	"errors"

	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// ErrPlanGone is for a label, a developer, a checklist or a task that is not there, or not any more.
var ErrPlanGone = errors.New("reports: that part of the plan is gone")

// orGone keeps every other error as it is.
func orGone(err error) error {
	if db.IsNotFound(err) {
		return ErrPlanGone
	}

	return err
}

// SetDueDate takes nil for none.
func SetDueDate(ctx context.Context, id int64, day *date.Date, actor models.UserRef) error {
	return change(ctx, id, func(ctx context.Context, report *models.Report) error {
		if same(report.DueOn, day) {
			return nil
		}
		moved := models.ActivityProperties{From: textOf(report.DueOn), To: textOf(day)}
		if err := model.Update(ctx, report, db.Values{"due_on": day}); err != nil {
			return err
		}

		return logPlan(ctx, id, models.ActionDueChanged, moved, actor)
	})
}

func textOf(day *date.Date) string {
	if day == nil {
		return ""
	}

	return day.String()
}

func logPlan(ctx context.Context, id int64, action models.Action, properties models.ActivityProperties, actor models.UserRef) error {
	return model.Create(ctx, &models.Activity{
		ReportID:   id,
		Actor:      actor,
		Action:     action,
		Properties: new(db.NewJSON(properties)),
	})
}
