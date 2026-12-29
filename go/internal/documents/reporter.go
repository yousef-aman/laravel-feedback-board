package documents

import (
	"cmp"
	"context"
	"fmt"
	"strings"
	"time"

	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

// ReportRow is a report in the list of its reporter.
type ReportRow struct {
	ID         int64         `json:"id"`
	Type       models.Type   `json:"type"`
	Title      string        `json:"title"`
	Status     models.Status `json:"status"`
	ActivityAt api.Time      `json:"activity_at"`
	Replies    int64         `json:"replies"`
	Unread     int64         `json:"unread"`
}

// ReporterReport is a report as its reporter reads it.
type ReporterReport struct {
	ID          int64             `json:"id"`
	Type        models.Type       `json:"type"`
	Title       string            `json:"title"`
	Description *string           `json:"description"`
	Format      models.Format     `json:"format"`
	EditedAt    *api.Time         `json:"edited_at"`
	Editable    bool              `json:"editable"`
	Status      models.Status     `json:"status"`
	CreatedAt   api.Time          `json:"created_at"`
	PageURL     *string           `json:"page_url"`
	ClosedAt    *api.Time         `json:"closed_at"`
	Attachments []File            `json:"attachments"`
	Comments    []ReporterComment `json:"comments"`
	AskedAt     *api.Time         `json:"asked_at"`
	Confirmed   bool              `json:"confirmed"`
	ReadBefore  api.Time          `json:"read_before"`
}

type ReporterComment struct {
	ID          int64         `json:"id"`
	Role        models.Role   `json:"role"`
	Mine        bool          `json:"mine"`
	Body        string        `json:"body"`
	Format      models.Format `json:"format"`
	EditedAt    *api.Time     `json:"edited_at"`
	Editable    bool          `json:"editable"`
	CreatedAt   api.Time      `json:"created_at"`
	Attachments []File        `json:"attachments"`
}

// ReportsOf has the latest activity first, and counts nothing that is internal.
func ReportsOf(ctx context.Context, reporter models.UserRef) ([]ReportRow, error) {
	replies := db.Table("feedback_comments").
		SelectRaw("count(*)").
		WhereColumn("feedback_comments.feedback_item_id", "=", "feedback_items.id").
		WhereEq("feedback_comments.is_internal", false)
	unread := replies.
		WhereNe("feedback_comments.author_role", models.RoleReporter).
		WhereRaw("feedback_comments.created_at > coalesce(feedback_items.reporter_read_at, feedback_items.created_at)")

	type row struct {
		ID                 int64
		Type               models.Type
		Title              string
		Status             models.Status
		CreatedAt          time.Time
		ReporterActivityAt *time.Time
		Replies            int64
		Unread             int64
	}
	found, err := model.Query[models.Report]().
		Scope(models.ReportedBy(reporter)).
		OrderByRaw("coalesce(feedback_items.reporter_activity_at, feedback_items.created_at) desc").
		OrderByDesc("id").
		Select("id", "type", "title", "status", "created_at", "reporter_activity_at").
		SelectSub(replies, "replies").
		SelectSub(unread, "unread").
		Get[row](ctx)
	if err != nil {
		return nil, fmt.Errorf("documents: finding the reports of a reporter: %w", err)
	}

	rows := make([]ReportRow, len(found))
	for i, report := range found {
		rows[i] = ReportRow{
			ID:         report.ID,
			Type:       report.Type,
			Title:      report.Title,
			Status:     report.Status,
			ActivityAt: api.Time(*cmp.Or(report.ReporterActivityAt, &report.CreatedAt)),
			Replies:    report.Replies,
			Unread:     report.Unread,
		}
	}

	return rows, nil
}

// ReadReport shows the report to its reporter, who has read it now.
func ReadReport(ctx context.Context, report models.Report) (*ReporterReport, error) {
	// Before the comments are loaded, so that a reply that lands meanwhile stays unread.
	before, err := reports.MarkRead(ctx, report)
	if err != nil {
		return nil, err
	}
	document := &ReporterReport{
		ID:          report.ID,
		Type:        report.Type,
		Title:       report.Title,
		Description: described(report),
		Format:      report.Format(),
		EditedAt:    (*api.Time)(report.EditedAt),
		Editable:    report.EditableBy(report.Reporter),
		Status:      report.Status,
		CreatedAt:   api.Time(report.CreatedAt),
		AskedAt:     (*api.Time)(reports.AskedAt(ctx, report)),
		Confirmed:   report.ReporterAnswer != nil && *report.ReporterAnswer == models.AnswerFixed,
		ReadBefore:  api.Time(before),
	}
	if report.Meta != nil {
		document.PageURL = filled(report.Meta.V.URL)
	}
	if document.ClosedAt, err = closedAt(ctx, report); err != nil {
		return nil, err
	}
	if document.Attachments, err = ownFiles(ctx, report); err != nil {
		return nil, err
	}
	if document.Comments, err = conversation(ctx, report); err != nil {
		return nil, err
	}

	return document, nil
}

func described(report models.Report) *string {
	if report.Description == nil {
		return nil
	}

	return filled(*report.Description)
}

// filled is nil for a text without a word.
func filled(text string) *string {
	if strings.TrimSpace(text) == "" {
		return nil
	}

	return &text
}

func closedAt(ctx context.Context, report models.Report) (*api.Time, error) {
	if report.Status != models.StatusClosed && report.Status != models.StatusDeclined {
		return nil, nil
	}
	last, err := model.Query[models.Activity]().
		WhereEq("feedback_item_id", report.ID).
		WhereEq("action", models.ActionStatusChanged).
		Max[*time.Time](ctx, "created_at")
	if err != nil {
		return nil, fmt.Errorf("documents: finding when report %d was closed: %w", report.ID, err)
	}

	return (*api.Time)(last), nil
}

func ownFiles(ctx context.Context, report models.Report) ([]File, error) {
	found, err := model.Query[models.Attachment]().
		WhereEq("feedback_item_id", report.ID).
		WhereNull("feedback_comment_id").
		OrderBy("id").
		Get(ctx)
	if err != nil {
		return nil, fmt.Errorf("documents: finding the files of report %d: %w", report.ID, err)
	}

	return newFiles(ctx, found)
}

// conversation has no internal note, whoever is looking.
func conversation(ctx context.Context, report models.Report) ([]ReporterComment, error) {
	found, err := model.Query[models.Comment]().
		WhereEq("feedback_item_id", report.ID).
		WhereEq("is_internal", false).
		WithWhere("attachments", func(q *model.Builder[models.Attachment]) *model.Builder[models.Attachment] { return q.OrderBy("id") }).
		OrderBy("created_at").
		OrderBy("id").
		Get(ctx)
	if err != nil {
		return nil, fmt.Errorf("documents: finding the comments of report %d: %w", report.ID, err)
	}

	comments := make([]ReporterComment, len(found))
	for i, comment := range found {
		files, err := newFiles(ctx, comment.Attachments)
		if err != nil {
			return nil, err
		}
		comments[i] = ReporterComment{
			ID:          comment.ID,
			Role:        comment.AuthorRole,
			Mine:        comment.Author == report.Reporter,
			Body:        comment.Body,
			Format:      comment.Format(),
			EditedAt:    (*api.Time)(comment.EditedAt),
			Editable:    report.Status.TakesEdits() && comment.AuthorRole == models.RoleReporter && comment.WrittenBy(report.Reporter),
			CreatedAt:   api.Time(comment.CreatedAt),
			Attachments: files,
		}
	}

	return comments, nil
}
