package reports

import (
	"context"
	"fmt"
	"time"

	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/str"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
)

const (
	filesWindow       = 30 * time.Minute
	maxReporterLength = 255
)

type Draft struct {
	Type        models.Type
	Title       string
	Description *string
	Meta        models.Meta
}

func Create(ctx context.Context, project string, reporter people.Person, draft Draft) (*models.Report, error) {
	now := date.Now(ctx)
	report := &models.Report{
		Project:            project,
		Reporter:           reporter.Ref,
		ReporterName:       optional(str.Take(reporter.Name, maxReporterLength)),
		ReporterEmail:      optional(str.Take(reporter.Email, maxReporterLength)),
		Title:              draft.Title,
		Description:        draft.Description,
		Type:               draft.Type,
		Status:             models.StatusNew,
		Meta:               new(db.NewJSON(draft.Meta)),
		ReporterActivityAt: new(now),
		CreatedAt:          now,
		UpdatedAt:          now,
	}

	err := db.Transaction(ctx, func(ctx context.Context) error {
		if err := model.Create(ctx, report); err != nil {
			return err
		}

		err := model.Create(ctx, &models.Activity{
			ReportID:  report.ID,
			Actor:     reporter.Ref,
			Action:    models.ActionCreated,
			ToStatus:  new(models.StatusNew),
			CreatedAt: now,
		})
		if err != nil {
			return err
		}

		return tell(ctx, events.Created{ReportID: report.ID})
	})
	if err != nil {
		return nil, fmt.Errorf("reports: storing a report: %w", err)
	}

	return report, nil
}

// FilesUntil is the last moment to add a file to a report or a comment of that age.
func FilesUntil(createdAt time.Time) time.Time {
	return createdAt.Add(filesWindow)
}

func optional(text string) *string {
	if text == "" {
		return nil
	}

	return &text
}
