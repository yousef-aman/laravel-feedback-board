package handlers_test

import (
	"fmt"
	"reflect"
	"slices"
	"strconv"
	"strings"
	"testing"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

func textOfID(id int64) string { return strconv.FormatInt(id, 10) }

func longText(characters int) string { return strings.Repeat("é", characters) }

// checklist adds a checklist with the tasks to the report.
func (d desk) checklist(report models.Report, title string, texts ...string) checklist {
	d.t.Helper()
	lists := d.changed(report, "/checklists", map[string]any{"title": title}).Checklists
	added := lists[len(lists)-1]
	for _, text := range texts {
		lists = d.changed(report, fmt.Sprintf("/checklists/%d/tasks", added.ID), map[string]any{"text": text}).Checklists
	}

	return lists[len(lists)-1]
}

func idsOf(tasks []task) []int64 {
	ids := make([]int64, len(tasks))
	for i, task := range tasks {
		ids[i] = task.ID
	}

	return ids
}

func TestTheChecklistsOfAReport(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})
	now := desk.checklist(report, "Now", "Find it", "Fix it")
	later := desk.checklist(report, "Later")
	path := "/checklists/" + textOfID(now.ID)

	if len(now.Tasks) != 2 || now.Tasks[1].Text != "Fix it" || now.Tasks[1].Done || later.Tasks == nil {
		t.Errorf("the checklists are %+v and %+v", now, later)
	}
	now.Title = "First"
	if got := desk.changed(report, path, map[string]any{"title": "First"}).Checklists; !reflect.DeepEqual(got, []checklist{now, later}) {
		t.Errorf("the checklists are %+v, want %+v and %+v", got, now, later)
	}
	for range 2 {
		if got := desk.changed(report, path+"/delete", nil).Checklists; !reflect.DeepEqual(got, []checklist{later}) {
			t.Errorf("the checklists are %+v, want only %+v", got, later)
		}
	}
	desk.AssertDatabaseEmpty("feedback_tasks").AssertDatabaseEmpty("feedback_activities")
}

func TestTheTextAndTheMarkOfATaskChangeAlone(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})
	added := desk.checklist(report, "Now", "Find it", "Ask <b>Lena</b>").Tasks[1]
	path := "/tasks/" + textOfID(added.ID)

	for _, step := range []struct {
		change map[string]any
		want   task
	}{
		{map[string]any{"done": true}, task{added.ID, "Ask <b>Lena</b>", true}},
		{map[string]any{"text": "Ask her"}, task{added.ID, "Ask her", true}},
		{map[string]any{}, task{added.ID, "Ask her", true}},
		{map[string]any{"text": "Ask", "done": false}, task{added.ID, "Ask", false}},
	} {
		if got := desk.changed(report, path, step.change).Checklists[0].Tasks[1]; got != step.want {
			t.Errorf("%v made it %+v, want %+v", step.change, got, step.want)
		}
	}
	for range 2 {
		if got := desk.changed(report, path+"/delete", nil).Checklists[0].Tasks; len(got) != 1 {
			t.Errorf("the tasks are %+v, want one", got)
		}
	}
	desk.AssertDatabaseEmpty("feedback_activities")
}

func TestTheOrderOfTheTasks(t *testing.T) {
	t.Parallel()
	for name, test := range map[string]struct {
		later        bool
		above, below int // numbers of tasks, 0 for none, and 9 for one that is gone
		now, then    []int
	}{
		"below one":                    {above: 2, below: 3, now: []int{2, 1, 3}, then: []int{4, 5}},
		"to the end":                   {above: 3, now: []int{2, 3, 1}, then: []int{4, 5}},
		"above one":                    {below: 2, now: []int{1, 2, 3}, then: []int{4, 5}},
		"to the start of another list": {later: true, below: 4, now: []int{2, 3}, then: []int{1, 4, 5}},
		"between two of another list":  {later: true, above: 4, below: 5, now: []int{2, 3}, then: []int{4, 1, 5}},
		"below one that is gone":       {later: true, above: 9, below: 5, now: []int{2, 3}, then: []int{4, 1, 5}},
		"with no neighbour left":       {later: true, above: 9, below: 9, now: []int{2, 3}, then: []int{4, 5, 1}},
		"with no neighbour":            {now: []int{2, 3, 1}, then: []int{4, 5}},
		"next to itself":               {above: 1, below: 1, now: []int{2, 3, 1}, then: []int{4, 5}},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			desk := newDesk(t)
			report := desk.report(models.Report{})
			now, later := desk.checklist(report, "Now", "1", "2", "3"), desk.checklist(report, "Later", "4", "5")
			ids := append(append([]int64{0}, idsOf(now.Tasks)...), idsOf(later.Tasks)...)
			neighbour := func(number int) any {
				switch {
				case number == 0:
					return nil
				case number == 9:
					return ids[5] + 1
				default:
					return ids[number]
				}
			}
			to := now.ID
			if test.later {
				to = later.ID
			}

			lists := desk.changed(report, fmt.Sprintf("/tasks/%d/move", ids[1]), map[string]any{
				"checklist": to, "above": neighbour(test.above), "below": neighbour(test.below),
			}).Checklists

			for i, want := range [][]int{test.now, test.then} {
				var numbers []int
				for _, task := range lists[i].Tasks {
					number, _ := strconv.Atoi(task.Text)
					numbers = append(numbers, number)
				}
				if !slices.Equal(numbers, want) {
					t.Errorf("list %d has the tasks %v, want %v", i, numbers, want)
				}
			}
		})
	}
}

func TestChecklistsAreFoundInTheirOwnReportAlone(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report, other := desk.report(models.Report{}), desk.report(models.Report{})
	mine, theirs := desk.checklist(report, "Mine", "My task"), desk.checklist(other, "Theirs", "Their task")
	list, task := textOfID(theirs.ID), textOfID(theirs.Tasks[0].ID)
	before := desk.open(desk.omar, report).Checklists

	for name, test := range map[string]struct {
		path string
		body map[string]any
	}{
		"renaming a list":            {"/checklists/" + list, map[string]any{"title": "Mine"}},
		"deleting a list":            {"/checklists/" + list + "/delete", nil},
		"adding a task":              {"/checklists/" + list + "/tasks", map[string]any{"text": "Mine"}},
		"changing a task":            {"/tasks/" + task, map[string]any{"done": true}},
		"moving a task away":         {"/tasks/" + textOfID(mine.Tasks[0].ID) + "/move", map[string]any{"checklist": theirs.ID}},
		"moving a task here":         {"/tasks/" + task + "/move", map[string]any{"checklist": mine.ID}},
		"deleting a task":            {"/tasks/" + task + "/delete", nil},
		"a number that is too large": {"/tasks/99999999999999999999/delete", nil},
	} {
		t.Run(name, func(t *testing.T) {
			answer := desk.change(report, test.path, test.body)
			if strings.HasSuffix(test.path, "/delete") {
				answer.AssertOK()
			} else {
				answer.AssertConflict().AssertJSONPath("code", "gone")
			}
			if got := developerReportOf(t, answer); got.ID != report.ID || !reflect.DeepEqual(got.Checklists, before) {
				t.Errorf("the answer has report %d with %+v, want %+v", got.ID, got.Checklists, before)
			}
			if got := desk.open(desk.omar, other).Checklists; !reflect.DeepEqual(got, []checklist{theirs}) {
				t.Errorf("the other report has %+v, want %+v", got, theirs)
			}
		})
	}
	for _, path := range []string{"/checklists/first", "/checklists/first/delete", "/checklists/first/tasks", "/tasks/first", "/tasks/first/move", "/tasks/-1/delete"} {
		desk.change(report, path, nil).AssertNotFound()
	}
}

func TestTheFieldsOfAChecklistAreChecked(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})
	list := desk.checklist(report, "Now", "Find it")
	tasks, one := fmt.Sprintf("/checklists/%d/tasks", list.ID), "/tasks/"+textOfID(list.Tasks[0].ID)

	for name, test := range map[string]struct {
		path  string
		body  map[string]any
		field string
	}{
		"no title":                  {"/checklists", map[string]any{}, "title"},
		"an empty title":            {"/checklists", map[string]any{"title": " "}, "title"},
		"a title too long":          {"/checklists", map[string]any{"title": longText(121)}, "title"},
		"no new title":              {"/checklists/" + textOfID(list.ID), map[string]any{"title": nil}, "title"},
		"an empty task":             {tasks, map[string]any{"text": " "}, "text"},
		"a task too long":           {tasks, map[string]any{"text": longText(501)}, "text"},
		"a text that is taken away": {one, map[string]any{"text": nil}, "text"},
		"a new text too long":       {one, map[string]any{"text": longText(501)}, "text"},
		"a mark that is no mark":    {one, map[string]any{"done": "maybe"}, "done"},
		"a mark that is empty":      {one, map[string]any{"done": nil}, "done"},
		"a move without a list":     {one + "/move", map[string]any{"above": 1}, "checklist"},
	} {
		t.Run(name, func(t *testing.T) {
			onlyInvalid(t, desk.change(report, test.path, test.body), test.field)
		})
	}
	if got := desk.open(desk.omar, report).Checklists; !reflect.DeepEqual(got, []checklist{list}) {
		t.Errorf("the checklists are %+v, want %+v", got, list)
	}
	desk.change(report, "/checklists", map[string]any{"title": longText(120)}).AssertCreated()
	desk.change(report, tasks, map[string]any{"text": longText(500)}).AssertCreated()
}

func TestACardShowsHowMuchIsDone(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})
	desk.checklist(report, "Empty")
	if got := desk.card(desk.omar, report).Tasks; got != nil {
		t.Errorf("a card without tasks shows %+v", got)
	}
	list := desk.checklist(report, "Now", "1", "2", "3")
	desk.changed(report, "/tasks/"+textOfID(list.Tasks[1].ID), map[string]any{"done": true})

	if got := desk.card(desk.omar, report).Tasks; got == nil || *got != (tasksDone{1, 3}) {
		t.Errorf("the card shows %+v, want 1 of 3", got)
	}
}
