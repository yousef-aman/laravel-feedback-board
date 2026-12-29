package documents

import (
	"context"
	"fmt"

	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
)

// Label is one of the board's own.
type Label struct {
	ID    int64        `json:"id"`
	Name  string       `json:"name"`
	Color models.Color `json:"color"`
}

// Labels has the oldest first.
func Labels(ctx context.Context) ([]Label, error) {
	found, err := model.Query[models.Label]().OrderBy("id").Get(ctx)
	if err != nil {
		return nil, fmt.Errorf("documents: finding the labels: %w", err)
	}

	labels := make([]Label, len(found))
	for i, label := range found {
		labels[i] = Label{ID: label.ID, Name: label.Name, Color: label.Color}
	}

	return labels, nil
}

// Member has a key in place of the id of a user.
type Member struct {
	Key  string `json:"key"`
	Name string `json:"name"`
}

func Team(found []people.Person) []Member {
	team := make([]Member, len(found))
	for i, person := range found {
		team[i] = Member{Key: person.Ref.Key(), Name: person.Label()}
	}

	return team
}

type Checklist struct {
	ID    int64  `json:"id"`
	Title string `json:"title"`
	Tasks []Task `json:"tasks"`
}

type Task struct {
	ID   int64  `json:"id"`
	Text string `json:"text"`
	Done bool   `json:"done"`
}

// Plan is how the developers mean to work on a report. Its reporter never sees any of it.
type Plan struct {
	Labels     []int64     `json:"labels"`
	DueOn      *date.Date  `json:"due_on"`
	Members    []Member    `json:"members"`
	Checklists []Checklist `json:"checklists"`
}

// planRows are what the database has of the plan of one report.
type planRows struct {
	labels     []int64
	members    []models.Member
	checklists []models.Checklist
}

func planRowsOf(ctx context.Context, report int64) (rows planRows, err error) {
	rows.labels, err = db.Table("feedback_item_label").
		WhereEq("feedback_item_id", report).
		OrderBy("feedback_label_id").
		Pluck[int64](ctx, "feedback_label_id")
	if err != nil {
		return rows, err
	}
	rows.members, err = model.Query[models.Member]().WhereEq("feedback_item_id", report).OrderBy("id").Get(ctx)
	if err != nil {
		return rows, err
	}
	rows.checklists, err = model.Query[models.Checklist]().WhereEq("feedback_item_id", report).Scope(models.WithTasks).Get(ctx)

	return rows, err
}

func (p planRows) people() []models.UserRef {
	people := make([]models.UserRef, len(p.members))
	for i, member := range p.members {
		people[i] = member.User
	}

	return people
}

func (p planRows) document(dueOn *date.Date, names names) Plan {
	plan := Plan{
		Labels:     p.labels,
		DueOn:      dueOn,
		Members:    make([]Member, len(p.members)),
		Checklists: make([]Checklist, len(p.checklists)),
	}
	for i, member := range p.members {
		plan.Members[i] = Member{Key: member.User.Key(), Name: names.label(member.User)}
	}
	for i, list := range p.checklists {
		plan.Checklists[i] = Checklist{ID: list.ID, Title: list.Title, Tasks: make([]Task, len(list.Tasks))}
		for j, task := range list.Tasks {
			plan.Checklists[i].Tasks[j] = Task{ID: task.ID, Text: task.Text, Done: task.Done}
		}
	}

	return plan
}
