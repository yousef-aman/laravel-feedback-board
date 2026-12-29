package models

import (
	"time"

	"go.laravel.com/db"
	"go.laravel.com/model"
)

type Activity struct {
	model.Model

	ID         int64
	ReportID   int64   `db:"feedback_item_id"`
	Actor      UserRef `db:",embed"`
	Action     Action
	FromStatus *Status
	ToStatus   *Status
	Properties *db.JSON[ActivityProperties]
	CreatedAt  time.Time
}

func (Activity) TableName() string { return "feedback_activities" }

// ActivityProperties has the fields of every action. An activity fills only those of its own.
type ActivityProperties struct {
	IsInternal bool      `json:"is_internal,omitzero"`
	Assignee   *Assignee `json:",embed"`
	From       string    `json:"from,omitzero"`
	To         string    `json:"to,omitzero"`
	CommentID  int64     `json:"comment_id,omitzero"`
}

// Assignee is a [UserRef] in the names of an activity, for a member too. It is nobody for a report that was given back,
// and is missing altogether from some rows of the package for PHP, which has the same tables.
type Assignee struct {
	Type RefText `json:"assignee_type"`
	ID   RefText `json:"assignee_id"`
}
