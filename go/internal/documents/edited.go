package documents

import (
	"context"
	"fmt"

	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// EditedReport is what an author sees of a report after their edit.
type EditedReport struct {
	ID          int64         `json:"id"`
	Title       string        `json:"title"`
	Description *string       `json:"description"`
	Format      models.Format `json:"format"`
	EditedAt    *api.Time     `json:"edited_at"`
	Attachments []File        `json:"attachments"`
}

// EditedComment is what an author sees of a comment after their edit.
type EditedComment struct {
	ID          int64         `json:"id"`
	Body        string        `json:"body"`
	Format      models.Format `json:"format"`
	EditedAt    *api.Time     `json:"edited_at"`
	Attachments []File        `json:"attachments"`
}

// EditedReportOf reads the report as it is now.
func EditedReportOf(ctx context.Context, id int64) (*EditedReport, error) {
	report, err := model.Find[models.Report](ctx, id)
	if err != nil {
		return nil, err
	}
	files, err := ownFiles(ctx, report)
	if err != nil {
		return nil, err
	}

	return &EditedReport{
		ID:          report.ID,
		Title:       report.Title,
		Description: described(report),
		Format:      report.Format(),
		EditedAt:    (*api.Time)(report.EditedAt),
		Attachments: files,
	}, nil
}

// EditedCommentOf reads the comment as it is now.
func EditedCommentOf(ctx context.Context, id int64) (*EditedComment, error) {
	comment, err := model.Query[models.Comment]().
		WithWhere("attachments", func(q *model.Builder[models.Attachment]) *model.Builder[models.Attachment] { return q.OrderBy("id") }).
		Find(ctx, id)
	if err != nil {
		return nil, fmt.Errorf("documents: finding comment %d: %w", id, err)
	}
	files, err := newFiles(ctx, comment.Attachments)
	if err != nil {
		return nil, err
	}

	return &EditedComment{
		ID:          comment.ID,
		Body:        comment.Body,
		Format:      comment.Format(),
		EditedAt:    (*api.Time)(comment.EditedAt),
		Attachments: files,
	}, nil
}
