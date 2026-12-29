package reports

import (
	"context"
	"errors"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

var (
	ErrTakesNoEdits = errors.New("reports: the texts of a closed report stay as they are")
	ErrTextChanged  = errors.New("reports: the text was edited since its author opened it")
)

// Edit is what an author makes of a text they have sent already.
type Edit struct {
	// Title is for a report alone.
	Title  string
	Text   *string
	Format models.Format
	// Seen is when the text that they started from was edited, as the API wrote it. It is empty for one that never was.
	Seen string
}

// EditReport notifies nobody, as the screens say that the text was edited.
func EditReport(ctx context.Context, id int64, edit Edit, author models.UserRef) error {
	return change(ctx, id, func(ctx context.Context, report *models.Report) error {
		if err := report.AllowReporter(author); err != nil {
			return err
		}
		if err := edit.check(*report, report.EditedAt); err != nil {
			return err
		}
		format := edit.Format.Column(edit.Text)
		if report.Title != edit.Title || !same(report.Description, edit.Text) || !same(report.DescriptionFormat, format) {
			err := model.Update(ctx, report, db.Values{
				"title":              edit.Title,
				"description":        edit.Text,
				"description_format": format,
				"edited_at":          editTime(ctx, report.EditedAt),
			})
			if err != nil {
				return err
			}
		}

		return edit.dropImages(ctx, model.Query[models.Attachment]().WhereEq("feedback_item_id", id).WhereNull("feedback_comment_id"))
	})
}

// EditComment notifies nobody, as the screens say that the text was edited.
func EditComment(ctx context.Context, comment models.Comment, edit Edit, author models.UserRef) error {
	return change(ctx, comment.ReportID, func(ctx context.Context, report *models.Report) error {
		stored, err := model.Query[models.Comment]().LockForUpdate().Find(ctx, comment.ID)
		if err != nil {
			return err
		}
		if err := auth.Allow(stored.WrittenBy(author)); err != nil {
			return err
		}
		if err := edit.check(*report, stored.EditedAt); err != nil {
			return err
		}
		format := edit.Format.Column(edit.Text)
		if stored.Body != *edit.Text || !same(stored.BodyFormat, format) {
			err := model.Update(ctx, &stored, db.Values{"body": *edit.Text, "body_format": format, "edited_at": editTime(ctx, stored.EditedAt)})
			if err != nil {
				return err
			}
		}

		return edit.dropImages(ctx, model.Query[models.Attachment]().WhereEq("feedback_comment_id", comment.ID))
	})
}

func (e Edit) check(report models.Report, editedAt *time.Time) error {
	if !report.Status.TakesEdits() {
		return ErrTakesNoEdits
	}
	stored := ""
	if editedAt != nil {
		stored = api.Time(*editedAt).String()
	}
	if stored != e.Seen {
		return ErrTextChanged
	}

	return nil
}

// editTime is at least a second after the edit before, as a screen that shows an older text sees whole seconds alone.
func editTime(ctx context.Context, before *time.Time) time.Time {
	now := date.Now(ctx).Truncate(time.Second)
	if before == nil || now.After(*before) {
		return now
	}

	return before.Truncate(time.Second).Add(time.Second)
}

// dropImages deletes the images that were taken out of the text. A file beside it stays.
func (e Edit) dropImages(ctx context.Context, own *model.Builder[models.Attachment]) error {
	text := ""
	if e.Text != nil {
		text = *e.Text
	}

	return deleteFiles(ctx, own.WhereNotNull("inline_key").WhereNotIn("inline_key", files.Mentions(text)))
}

func same[T comparable](a, b *T) bool {
	return a == b || a != nil && b != nil && *a == *b
}
