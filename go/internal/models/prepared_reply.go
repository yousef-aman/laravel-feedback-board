package models

import (
	"crypto/sha256"
	"encoding/hex"
	"fmt"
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
	ApprovedVia     *Via
	ApprovedAt      *time.Time
	SentVia         *Via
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

// Waiting is a scope for the replies that a developer can still send.
func (PreparedReply) Waiting(q *model.Builder[PreparedReply]) *model.Builder[PreparedReply] {
	return q.WhereIn("state", WaitingReplies)
}

// Image is the file that goes to the reporter with the reply, or nil.
func (r PreparedReply) Image() *Attachment {
	if r.ImagePath == nil {
		return nil
	}

	return &Attachment{Disk: *r.ImageDisk, Path: *r.ImagePath, OriginalName: *r.ImageName, MIME: r.ImageMIME, Size: *r.ImageSize}
}

// Fingerprint changes with everything that a developer sees before sending the reply. The time of the last
// change is no part of it, as two changes in the same second would share it.
func (r PreparedReply) Fingerprint() string {
	var image string
	if r.ImagePath != nil {
		image = *r.ImagePath
	}
	seen := fmt.Sprintf("%d %q %q %q %q %q %q", r.ID, r.State, r.Outcome, r.Body, image, r.ApprovedBy.Type, r.ApprovedBy.ID)
	sum := sha256.Sum256([]byte(seen))

	return hex.EncodeToString(sum[:])
}
