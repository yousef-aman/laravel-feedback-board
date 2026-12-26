package reports

import (
	"context"
	"fmt"
	"time"

	"go.laravel.com/date"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// FirstVisit is when the developer opened the board for the first time, which may be now. Nothing from before is news.
func FirstVisit(ctx context.Context, developer models.UserRef) (time.Time, error) {
	// Two tabs can both be the first, so the earlier one counts.
	first, err := model.Query[models.Read]().
		WhereNull("feedback_item_id").
		WhereEq("reader", developer).
		Min[*time.Time](ctx, "read_at")
	if err != nil {
		return time.Time{}, fmt.Errorf("reports: finding the first visit of a developer: %w", err)
	}
	if first != nil {
		return *first, nil
	}

	visit := &models.Read{Reader: developer, ReadAt: date.Now(ctx)}
	if err := model.Create(ctx, visit); err != nil {
		return time.Time{}, fmt.Errorf("reports: storing the first visit of a developer: %w", err)
	}

	return visit.ReadAt, nil
}

// MarkReadBy says that the developer sees the report now. The comments from before are no news any more.
func MarkReadBy(ctx context.Context, developer models.UserRef, id int64) error {
	read := models.Read{ReportID: &id, Reader: developer, ReadAt: date.Now(ctx)}
	_, err := model.Upsert(ctx, []models.Read{read}, []string{"reader_type", "reader_id", "feedback_item_id"}, "read_at")
	if err != nil {
		return fmt.Errorf("reports: marking report %d as read: %w", id, err)
	}

	return nil
}
