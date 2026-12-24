package feedbackboard

import (
	"context"
	"time"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

// removalTimeout ends a removal that waits for a locked row, as it goes on when the browser goes away.
const removalTimeout = 5 * time.Minute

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
//
// A new report that the user is sending at that moment can still arrive after
// the call. To be certain, call it once more a minute later.
func ForgetReporter(ctx context.Context, userID string) (int, error) {
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), removalTimeout)
	defer cancel()

	return reports.Forget(ctx, models.NewUserRef(boardOf(ctx).userType, userID))
}

// DeleteReport deletes a report with its conversation and files, and returns
// whether it was there.
func DeleteReport(ctx context.Context, reportID int64) (bool, error) {
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), removalTimeout)
	defer cancel()

	return reports.Delete(ctx, reportID)
}
