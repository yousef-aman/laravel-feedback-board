package reports_test

import (
	"context"
	"errors"
	"slices"
	"testing"

	"go.laravel.com/date"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// team is of the one who asks alone.
func (d desk) team() reports.Team {
	return reports.Team{Notified: func(context.Context) ([]people.Person, error) { return nil, nil }, People: d.replies.People}
}

func person(user *testapp.User) people.Person {
	return people.Person{Ref: user.Ref(), Name: user.Name, Developer: true}
}

// tasks has the tasks of the report's checklists, from the oldest list and from the top.
func (d desk) tasks(report models.Report) [][]models.Task {
	d.t.Helper()
	lists, err := model.Query[models.Checklist]().WhereEq("feedback_item_id", report.ID).Scope(models.WithTasks).Get(d.Context())
	d.must(err)
	tasks := make([][]models.Task, len(lists))
	for i, list := range lists {
		tasks[i] = list.Tasks
	}

	return tasks
}

func TestTheSamePlanAtTheSameTimeIsStoredOnce(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.NewIsolated(t))
	report := d.report(models.Report{})
	label, err := reports.AddLabel(d.Context(), "Phones", models.ColorRed)
	d.must(err)
	day := &date.Date{Year: 2026, Month: 11, Day: 5}

	var acts []func() error
	for range 4 {
		acts = append(acts,
			func() error { return reports.PutLabel(d.Context(), report.ID, label.ID) },
			func() error { return d.team().AddMember(d.Context(), report.ID, d.omar.Ref().Key(), person(d.omar)) },
			func() error { return reports.SetDueDate(d.Context(), report.ID, day, d.omar.Ref()) },
		)
	}
	d.must(errors.Join(together(acts...)...))

	d.AssertDatabaseCount("feedback_item_label", 1).AssertDatabaseCount("feedback_item_members", 1)
	var actions []models.Action
	for _, line := range d.history(report) {
		actions = append(actions, line.Action)
	}
	slices.Sort(actions)
	if want := []models.Action{models.ActionDueChanged, models.ActionMemberAdded}; !slices.Equal(actions, want) {
		t.Errorf("the history has %v, want %v", actions, want)
	}
}

func TestTasksThatMoveAtTheSameTimeKeepTheirPlaces(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.NewIsolated(t))
	report := d.report(models.Report{})
	d.must(reports.AddChecklist(d.Context(), report.ID, "Now"))
	d.must(reports.AddChecklist(d.Context(), report.ID, "Later"))
	lists, err := model.Query[models.Checklist]().OrderBy("id").Get(d.Context())
	d.must(err)

	var adds []func() error
	for _, text := range []string{"1", "2", "3", "4"} {
		adds = append(adds, func() error { return reports.AddTask(d.Context(), report.ID, lists[0].ID, text) })
	}
	d.must(errors.Join(together(adds...)...))
	var moves []func() error
	for _, task := range d.tasks(report)[0] {
		moves = append(moves, func() error {
			return reports.MoveTask(d.Context(), report.ID, task.ID, lists[1].ID, reports.Place{})
		})
	}
	d.must(errors.Join(together(moves...)...))

	stored := d.tasks(report)
	if len(stored[0]) != 0 || len(stored[1]) != 4 {
		t.Fatalf("the lists have the tasks %+v", stored)
	}
	for i, task := range stored[1] {
		if task.Position != int64(i+1) {
			t.Errorf("task %d is at %d", i, task.Position)
		}
	}
}

func TestALabelIsDeletedWhileItIsPutOnReports(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.NewIsolated(t))
	for range 5 {
		label, err := reports.AddLabel(d.Context(), "Phones", models.ColorRed)
		d.must(err)
		var acts []func() error
		for range 4 {
			report := d.report(models.Report{})
			acts = append(acts, func() error { return reports.PutLabel(d.Context(), report.ID, label.ID) })
		}
		failed := together(append(acts, func() error { return reports.DeleteLabel(d.Context(), label.ID) })...)

		d.must(failed[len(acts)])
		for _, err := range failed[:len(acts)] {
			if err != nil && !errors.Is(err, reports.ErrPlanGone) {
				t.Errorf("a label was put with %v, want %v", err, reports.ErrPlanGone)
			}
		}
		d.AssertDatabaseEmpty("feedback_item_label").AssertDatabaseEmpty("feedback_labels")
	}
}

func TestADeletedReportTakesItsPlanWithIt(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	report, other := d.report(models.Report{}), d.report(models.Report{})
	label, err := reports.AddLabel(d.Context(), "Phones", models.ColorRed)
	d.must(err)
	for _, report := range []models.Report{report, other} {
		d.must(reports.PutLabel(d.Context(), report.ID, label.ID))
		d.must(d.team().AddMember(d.Context(), report.ID, d.omar.Ref().Key(), person(d.omar)))
		d.must(reports.AddChecklist(d.Context(), report.ID, "Now"))
		list, err := model.Query[models.Checklist]().WhereEq("feedback_item_id", report.ID).First(d.Context())
		d.must(err)
		d.must(reports.AddTask(d.Context(), report.ID, list.ID, "Find it"))
	}

	_, err = reports.Delete(d.Context(), report.ID)
	d.must(err)

	for _, table := range []string{"feedback_labels", "feedback_item_label", "feedback_item_members", "feedback_checklists", "feedback_tasks"} {
		d.AssertDatabaseCount(table, 1)
	}
	if left := d.tasks(other); len(left) != 1 || len(left[0]) != 1 {
		t.Errorf("the other report has the tasks %+v", left)
	}
}
