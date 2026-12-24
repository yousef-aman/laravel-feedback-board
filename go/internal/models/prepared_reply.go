package models

import (
	"time"

	"go.laravel.com/model"
)

// PreparedReply is written by an agent and ends the report once a developer approves it.
type PreparedReply struct {
	model.Model

	ID              int64
	ReportID        int64 `db:"feedback_item_id"`
	Outcome         Status
	Body            string
	State           ReplyState
	CommitSHA       *string `db:"commit_sha"`
	AgentKeyID      *int64
	AgentKeyName    string
	PreparedBy      UserRef `db:",embed"`
	ApprovedBy      UserRef `db:",embed"`
	ApprovedVia     *string
	ApprovedAt      *time.Time
	SentVia         *string
	SentAt          *time.Time
	CommentID       *int64 `db:"feedback_comment_id"`
	ImageDisk       *string
	ImagePath       *string
	ImageName       *string
	ImageMIME       *string `db:"image_mime"`
	ImageSize       *int64
	UploadTokenHash *string
	UploadExpiresAt *time.Time
	CreatedAt       time.Time
	UpdatedAt       time.Time
}

func (PreparedReply) TableName() string { return "feedback_prepared_replies" }
