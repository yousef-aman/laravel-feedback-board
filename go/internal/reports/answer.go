package reports

import (
	"context"
	"time"

	"go.laravel.com/date"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// answerDays is how long a resolved report asks its reporter whether the problem is fixed.
const answerDays = 14

// AskedAt is the resolution that the reporter is asked about, or nil.
func AskedAt(ctx context.Context, report models.Report) *time.Time {
	if report.Status != models.StatusResolved || report.ReporterAnswer != nil || report.ResolvedAt == nil {
		return nil
	}
	if !report.ResolvedAt.After(date.Now(ctx).AddDate(0, 0, -answerDays)) {
		return nil
	}

	return report.ResolvedAt
}
