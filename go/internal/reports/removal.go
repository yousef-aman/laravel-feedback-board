package reports

import (
	"context"
	"fmt"

	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// CountFrom counts the reports that a person sent.
func CountFrom(ctx context.Context, person models.UserRef) (int, error) {
	count, err := model.Query[models.Report]().Scope(models.ReportedBy(person)).Count(ctx)
	if err != nil {
		return 0, fmt.Errorf("reports: counting the reports of user %s: %w", person.ID, err)
	}

	return count, nil
}

// Forget removes a person from the reports they sent, and counts those. The texts stay, and so does what others wrote.
func Forget(ctx context.Context, person models.UserRef) (int, error) {
	count := 0
	err := db.Transaction(ctx, func(ctx context.Context) error {
		for {
			batch, err := db.Table("feedback_items").
				Select("id", "meta").
				WhereEq("reporter_type", person.Type).
				WhereEq("reporter_id", person.ID).
				OrderBy("id").
				Limit(100).
				LockForUpdate().
				Get[sentReport](ctx)
			if err != nil || len(batch) == 0 {
				return err
			}
			if err := forget(ctx, person, batch); err != nil {
				return err
			}
			count += len(batch)
		}
	})
	if err != nil {
		return 0, fmt.Errorf("reports: forgetting user %s: %w", person.ID, err)
	}

	return count, nil
}

// sentReport has the meta as it is stored, with what this version doesn't know.
type sentReport struct {
	ID   int64
	Meta *db.JSON[any]
}

func forget(ctx context.Context, person models.UserRef, batch []sentReport) error {
	ids := make([]int64, 0, len(batch))
	for _, report := range batch {
		ids = append(ids, report.ID)
		if report.Meta == nil {
			continue
		}
		removePerson(report.Meta.V)
		if _, err := db.Table("feedback_items").WhereEq("id", report.ID).Update(ctx, db.Values{"meta": report.Meta}); err != nil {
			return err
		}
	}

	theirs, err := model.Query[models.Comment]().
		WhereIn("feedback_item_id", ids).
		WhereEq("author_role", models.RoleReporter).
		LockForUpdate().
		Pluck[int64](ctx, "id")
	if err != nil {
		return err
	}
	for _, which := range []*model.Builder[models.Attachment]{
		model.Query[models.Attachment]().WhereIn("feedback_item_id", ids).WhereNull("feedback_comment_id"),
		model.Query[models.Attachment]().WhereIn("feedback_comment_id", theirs),
	} {
		if err := deleteFiles(ctx, which); err != nil {
			return err
		}
	}

	// Past the models, as this is no change of a report, so its times stay.
	_, err = db.Table("feedback_comments").
		WhereIn("id", theirs).
		Update(ctx, db.Values{"author_type": nil, "author_id": nil})
	if err != nil {
		return err
	}
	_, err = db.Table("feedback_activities").
		WhereIn("feedback_item_id", ids).
		WhereEq("actor_type", person.Type).
		WhereEq("actor_id", person.ID).
		Update(ctx, db.Values{"actor_type": nil, "actor_id": nil})
	if err != nil {
		return err
	}
	_, err = db.Table("feedback_items").
		WhereIn("id", ids).
		Update(ctx, db.Values{"reporter_type": nil, "reporter_id": nil, "reporter_name": nil, "reporter_email": nil})

	return err
}

// removePerson takes out what the browser told about the person. The code behind the page stays.
func removePerson(meta any) {
	fields, _ := meta.(map[string]any)
	delete(fields, "url")
	delete(fields, "user_agent")
	recorded, _ := fields["context"].(map[string]any)
	delete(recorded, "errors")
	page, _ := recorded["page"].(map[string]any)
	delete(page, "path")
}

// Delete removes a report with its conversation and files, and tells whether it was there.
func Delete(ctx context.Context, id int64) (bool, error) {
	err := change(ctx, id, func(ctx context.Context, report *models.Report) error {
		if err := deleteFiles(ctx, model.Query[models.Attachment]().WhereEq("feedback_item_id", id)); err != nil {
			return err
		}
		prepared, err := model.Query[models.PreparedReply]().WhereEq("feedback_item_id", id).LockForUpdate().Get(ctx)
		if err != nil {
			return err
		}
		for _, reply := range prepared {
			// It is no attachment yet.
			if image := reply.Image(); image != nil {
				if err := removeAfterCommit(ctx, *image); err != nil {
					return err
				}
			}
		}

		// The database deletes what else belongs to it.
		return model.Delete(ctx, report)
	})
	if db.IsNotFound(err) {
		return false, nil
	}

	return err == nil, err
}

// deleteFiles locks what it reads, as every read of a removal does: in the transaction of an app, a plain read of MySQL
// can be older than the lock on the report.
func deleteFiles(ctx context.Context, which *model.Builder[models.Attachment]) error {
	gone, err := which.LockForUpdate().Get(ctx)
	if err != nil || len(gone) == 0 {
		return err
	}
	if _, err := which.Delete(ctx); err != nil {
		return err
	}

	return removeAfterCommit(ctx, gone...)
}

// removeAfterCommit keeps the files when the change is undone.
func removeAfterCommit(ctx context.Context, gone ...models.Attachment) error {
	return db.AfterCommit(ctx, func(ctx context.Context) error {
		for _, file := range gone {
			files.Remove(ctx, file.Disk, file.Path)
		}

		return nil
	})
}
