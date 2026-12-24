package reports

import (
	"context"
	"fmt"
	"time"

	"go.laravel.com/date"
	"go.laravel.com/db"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// MarkRead says that the reporter has seen the replies so far, and gives the mark before.
func MarkRead(ctx context.Context, report models.Report) (time.Time, error) {
	before := report.CreatedAt
	if report.ReporterReadAt != nil {
		before = *report.ReporterReadAt
	}

	// Past the model, as this is no change of the report.
	_, err := db.Table(report.TableName()).WhereEq("id", report.ID).
		Update(ctx, db.Values{"reporter_read_at": date.Now(ctx)})
	if err != nil {
		return time.Time{}, fmt.Errorf("reports: marking report %d as read: %w", report.ID, err)
	}

	return before, nil
}
