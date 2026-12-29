package reports

import (
	"context"
	"fmt"

	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

func AddLabel(ctx context.Context, name string, color models.Color) (*models.Label, error) {
	label := &models.Label{Name: name, Color: color}
	if err := model.Create(ctx, label); err != nil {
		return nil, fmt.Errorf("reports: storing a label: %w", err)
	}

	return label, nil
}

func ChangeLabel(ctx context.Context, id int64, name string, color models.Color) error {
	label, err := model.Find[models.Label](ctx, id)
	if err == nil {
		err = model.Update(ctx, &label, db.Values{"name": name, "color": color})
	}
	if err != nil {
		return fmt.Errorf("reports: changing label %d: %w", id, orGone(err))
	}

	return nil
}

// DeleteLabel takes the label off every report, too.
func DeleteLabel(ctx context.Context, id int64) error {
	if _, err := model.Query[models.Label]().WhereEq("id", id).Delete(ctx); err != nil {
		return fmt.Errorf("reports: deleting label %d: %w", id, err)
	}

	return nil
}

// PutLabel puts a label on the report. The card shows it, so nothing is logged.
func PutLabel(ctx context.Context, id, label int64) error {
	return change(ctx, id, func(ctx context.Context, report *models.Report) error {
		// Nobody deletes it before it is on the report.
		found, err := model.Query[models.Label]().SharedLock().Find(ctx, label)
		if err != nil {
			return orGone(err)
		}
		_, err = model.AttachMissing(ctx, report, found)

		return err
	})
}

func TakeLabelOff(ctx context.Context, id, label int64) error {
	return change(ctx, id, func(ctx context.Context, report *models.Report) error {
		_, err := model.DetachFrom(ctx, report, "labels", label)

		return err
	})
}
