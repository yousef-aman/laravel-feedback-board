package documents

import (
	"cmp"
	"context"
	"fmt"
	"time"

	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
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
