package models

import (
	"time"

	"go.laravel.com/model"
)

type Label struct {
	model.Model

	ID        int64
	Name      string
	Color     Color
	CreatedAt time.Time
	UpdatedAt time.Time
}

func (Label) TableName() string { return "feedback_labels" }

// Member is a developer who works on a report. They stay on it when their account is gone.
type Member struct {
	model.Model

	ID       int64
	ReportID int64   `db:"feedback_item_id"`
	User     UserRef `db:"member,embed"`
}

func (Member) TableName() string { return "feedback_item_members" }

type Checklist struct {
	model.Model

	ID        int64
	ReportID  int64 `db:"feedback_item_id"`
	Title     string
	CreatedAt time.Time
	UpdatedAt time.Time

	Tasks []Task `model:"has_many,foreign_key=feedback_checklist_id"`
}

func (Checklist) TableName() string { return "feedback_checklists" }

// WithTasks has the oldest list first, and its tasks in their order.
func WithTasks(q *model.Builder[Checklist]) *model.Builder[Checklist] {
	return q.OrderBy("id").WithWhere("tasks", func(q *model.Builder[Task]) *model.Builder[Task] {
		return q.OrderBy("position").OrderBy("id")
	})
}

type Task struct {
	model.Model

	ID          int64
	ChecklistID int64 `db:"feedback_checklist_id"`
	Text        string
	Done        bool
	Position    int64
	CreatedAt   time.Time
	UpdatedAt   time.Time
}

func (Task) TableName() string { return "feedback_tasks" }
