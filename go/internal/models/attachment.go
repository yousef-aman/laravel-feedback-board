package models

import (
	"time"

	"go.laravel.com/model"
)

type Attachment struct {
	model.Model

	ID           int64
	ReportID     int64  `db:"feedback_item_id"`
	CommentID    *int64 `db:"feedback_comment_id"`
	Disk         string
	Path         string
	OriginalName string
	MIME         *string `db:"mime"`
	Size         int64
	// InlineKey is the name by which a text shows the image between its lines.
	InlineKey *string
	CreatedAt time.Time
	UpdatedAt time.Time

	Report  *Report  `model:"belongs_to,foreign_key=feedback_item_id"`
	Comment *Comment `model:"belongs_to,foreign_key=feedback_comment_id"`
}

func (Attachment) TableName() string { return "feedback_attachments" }
