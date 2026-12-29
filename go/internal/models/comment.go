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
	BodyFormat *Format
	IsInternal bool
	EditedAt   *time.Time
	CreatedAt  time.Time
	UpdatedAt  time.Time

	Report      *Report      `model:"belongs_to,foreign_key=feedback_item_id"`
	Attachments []Attachment `model:"has_many,foreign_key=feedback_comment_id"`
}

func (Comment) TableName() string { return "feedback_comments" }

// Format is Markdown for an agent, whose comments don't say it.
func (c Comment) Format() Format {
	if c.BodyFormat != nil {
		return *c.BodyFormat
	}
	if c.AuthorRole == RoleAI {
		return FormatMarkdown
	}

	return FormatPlain
}

// WrittenBy is false for what an agent wrote with the key of the user.
func (c Comment) WrittenBy(user UserRef) bool {
	return c.AuthorRole != RoleAI && c.Author == user
}
