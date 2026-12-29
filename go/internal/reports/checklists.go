package reports

import (
	"context"
	"slices"

	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// Nothing of a checklist is logged, as it shows itself what is done.

func AddChecklist(ctx context.Context, id int64, title string) error {
	return change(ctx, id, func(ctx context.Context, _ *models.Report) error {
		return model.Create(ctx, &models.Checklist{ReportID: id, Title: title})
	})
}

func RenameChecklist(ctx context.Context, id, checklist int64, title string) error {
	return change(ctx, id, func(ctx context.Context, _ *models.Report) error {
		found, err := checklistOf(ctx, id, checklist)
		if err != nil {
			return err
		}

		return model.Update(ctx, &found, db.Values{"title": title})
	})
}

// DeleteChecklist deletes the tasks, too. It is no error when the report has no such checklist any more.
func DeleteChecklist(ctx context.Context, id, checklist int64) error {
	return change(ctx, id, func(ctx context.Context, _ *models.Report) error {
		_, err := checklistsOf(id).WhereEq("id", checklist).Delete(ctx)

		return err
	})
}

// AddTask puts the task last.
func AddTask(ctx context.Context, id, checklist int64, text string) error {
	return change(ctx, id, func(ctx context.Context, _ *models.Report) error {
		if _, err := checklistOf(ctx, id, checklist); err != nil {
			return err
		}
		last, err := model.Query[models.Task]().WhereEq("feedback_checklist_id", checklist).Max[*int64](ctx, "position")
		if err != nil {
			return err
		}
		task := &models.Task{ChecklistID: checklist, Text: text, Position: 1}
		if last != nil {
			task.Position = *last + 1
		}

		return model.Create(ctx, task)
	})
}

// ChangeTask takes the columns that change.
func ChangeTask(ctx context.Context, id, task int64, changes db.Values) error {
	return change(ctx, id, func(ctx context.Context, _ *models.Report) error {
		found, err := taskOf(ctx, id, task)
		if err != nil {
			return err
		}

		return model.Update(ctx, &found, changes)
	})
}

// MoveTask puts the task in its place in a checklist of the same report. Without a place there it comes last.
func MoveTask(ctx context.Context, id, task, checklist int64, place Place) error {
	return change(ctx, id, func(ctx context.Context, _ *models.Report) error {
		moved, err := taskOf(ctx, id, task)
		if err != nil {
			return err
		}
		if _, err := checklistOf(ctx, id, checklist); err != nil {
			return err
		}
		tasks, err := model.Query[models.Task]().
			WhereEq("feedback_checklist_id", checklist).
			WhereNe("id", task).
			OrderBy("position").
			OrderBy("id").
			LockForUpdate().
			Get(ctx)
		if err != nil {
			return err
		}
		index := place.index(tasks, func(other models.Task) int64 { return other.ID })
		if index < 0 {
			index = len(tasks)
		}

		for i, one := range slices.Insert(tasks, index, moved) {
			if err := model.Update(ctx, &one, db.Values{"feedback_checklist_id": checklist, "position": int64(i + 1)}); err != nil {
				return err
			}
		}

		return nil
	})
}

// DeleteTask is no error when the report has no such task any more.
func DeleteTask(ctx context.Context, id, task int64) error {
	return change(ctx, id, func(ctx context.Context, _ *models.Report) error {
		_, err := tasksOf(id).WhereEq("id", task).Delete(ctx)

		return err
	})
}

func checklistsOf(id int64) *model.Builder[models.Checklist] {
	return model.Query[models.Checklist]().WhereEq("feedback_item_id", id)
}

func checklistOf(ctx context.Context, id, checklist int64) (models.Checklist, error) {
	found, err := checklistsOf(id).LockForUpdate().Find(ctx, checklist)

	return found, orGone(err)
}

func tasksOf(id int64) *model.Builder[models.Task] {
	return model.Query[models.Task]().
		WhereIn("feedback_checklist_id", db.Table("feedback_checklists").Select("id").WhereEq("feedback_item_id", id))
}

func taskOf(ctx context.Context, id, task int64) (models.Task, error) {
	found, err := tasksOf(id).LockForUpdate().Find(ctx, task)

	return found, orGone(err)
}
