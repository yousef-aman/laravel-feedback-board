package models

import (
	"time"

	"go.laravel.com/model"
)

type Comment struct {
	model.Model

	ID         int64
	ReportID   int64   `db:"feedback_item_id"`
	Author     UserRef `db:",embed"`
	AuthorRole Role
	Body       string
	IsInternal bool
	CreatedAt  time.Time
	UpdatedAt  time.Time

	Report      *Report      `model:"belongs_to,foreign_key=feedback_item_id"`
	Attachments []Attachment `model:"has_many,foreign_key=feedback_comment_id"`
}

func (Comment) TableName() string { return "feedback_comments" }
