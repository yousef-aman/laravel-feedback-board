package feedbackboard

import (
	"context"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

// ForgetReporter removes a user from the reports they sent, and returns how
// many those were. Call it when you delete an account, before or after:
//
//	if _, err := feedbackboard.ForgetReporter(r, user.AuthIdentifier()); err != nil {
//		return web.Fail(err)
//	}
//
// The user's name, address and ID, the page they were on and the files they
// attached are deleted. The reports stay for the developers, with their texts
// and with what others wrote.
func ForgetReporter(ctx context.Context, userID string) (int, error) {
	reporter := models.UserRef{Type: models.RefText(boardOf(ctx).userType), ID: models.RefText(userID)}

	// It goes on when the browser goes away.
	return reports.Forget(context.WithoutCancel(ctx), reporter)
}

// DeleteReport deletes a report with its conversation and files, and returns
// whether it was there.
func DeleteReport(ctx context.Context, reportID int64) (bool, error) {
	return reports.Delete(context.WithoutCancel(ctx), reportID)
}
