package models

import (
	"encoding/json/v2"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

type Report struct {
	model.Model

	ID                 int64
	Project            string
	Reporter           UserRef `db:",embed"`
	ReporterName       *string
	ReporterEmail      *string
	Title              string
	Description        *string
	DescriptionFormat  *Format
	Type               Type
	Status             Status
	Priority           *Priority
	Assignee           UserRef `db:",embed"`
	Meta               *db.JSON[Meta]
	ExternalRefs       *db.JSON[ExternalRefs]
	ResolvedAt         *time.Time
	ReporterReadAt     *time.Time
	ReporterActivityAt *time.Time
	ReporterAnswer     *Answer
	ReporterAnsweredAt *time.Time
	EditedAt           *time.Time
	DueOn              *date.Date
	CreatedAt          time.Time
	UpdatedAt          time.Time

	Comments    []Comment    `model:"has_many,foreign_key=feedback_item_id"`
	Attachments []Attachment `model:"has_many,foreign_key=feedback_item_id"`
	Activities  []Activity   `model:"has_many,foreign_key=feedback_item_id"`
	Labels      []Label      `model:"belongs_to_many,table=feedback_item_label,parent_column=feedback_item_id,related_column=feedback_label_id"`
	Members     []Member     `model:"has_many,foreign_key=feedback_item_id"`
	Checklists  []Checklist  `model:"has_many,foreign_key=feedback_item_id"`

	CommentsCount    int64 `model:"count"`
	AttachmentsCount int64 `model:"count"`

	WaitingReply *PreparedReply `model:"has_one,foreign_key=feedback_item_id,scope=Waiting,of_many=latest"`
}

func (Report) TableName() string { return "feedback_items" }

// AllowReporter is asked again under the lock of a change, as the reporter can be forgotten while they send it.
func (r Report) AllowReporter(user UserRef) error {
	return auth.Allow(r.Reporter == user)
}

func (r Report) Format() Format {
	if r.DescriptionFormat == nil {
		return FormatPlain
	}

	return *r.DescriptionFormat
}

// EditableBy is for the title and the description, which belong to the reporter on every screen.
func (r Report) EditableBy(user UserRef) bool {
	return r.Status.TakesEdits() && r.Reporter == user
}

func ReportedBy(user UserRef) func(*model.Builder[Report]) *model.Builder[Report] {
	return func(q *model.Builder[Report]) *model.Builder[Report] {
		return q.WhereEq("reporter", user)
	}
}

// Meta is never shown to the reporter.
type Meta struct {
	URL       string   `json:"url,omitzero"`
	UserAgent string   `json:"user_agent,omitzero"`
	Locale    string   `json:"locale,omitzero"`
	Context   *Context `json:"context,omitzero"`
}

// UnmarshalJSON takes an empty list too, as a row of the package for PHP may hold one in place of an empty object.
func (m *Meta) UnmarshalJSON(data []byte) error {
	if string(data) == "[]" {
		*m = Meta{}

		return nil
	}
	type fields Meta

	return json.Unmarshal(data, (*fields)(m))
}

type ExternalRefs struct {
	PullRequest string `json:"pr_url,omitzero"`
}
