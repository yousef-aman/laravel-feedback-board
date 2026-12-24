package reports

import (
	"context"
	"errors"
	"strings"
	"time"

	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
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

// ErrLate is for an answer to a question that the report no longer asks.
var ErrLate = errors.New("reports: the report no longer asks about that resolution")

// Verdict is what a reporter says to "Did this fix the problem?".
type Verdict struct {
	Fixed bool
	// AskedAt is the resolution that the question was about.
	AskedAt time.Time
	// Note says what is still wrong. It may be empty.
	Note string
}

// Answer stores what the reporter said. Without a fix the report is in review again.
func Answer(ctx context.Context, answered models.Report, verdict Verdict) error {
	return change(ctx, answered.ID, func(ctx context.Context, report *models.Report) error {
		if err := report.AllowReporter(answered.Reporter); err != nil {
			return err
		}
		asked := AskedAt(ctx, *report)
		// Pages know the time to the second.
		if asked == nil || asked.Unix() != verdict.AskedAt.Unix() {
			return ErrLate
		}
		if verdict.Fixed {
			return storeAnswer(ctx, report, models.AnswerFixed, models.Activity{Action: models.ActionReporterConfirmed})
		}

		return reopen(ctx, report, verdict.Note)
	})
}

func reopen(ctx context.Context, report *models.Report, note string) error {
	reopened := models.Activity{Action: models.ActionReporterReopened}
	var commentID int64
	if strings.TrimSpace(note) != "" {
		comment := &models.Comment{ReportID: report.ID, Author: report.Reporter, AuthorRole: models.RoleReporter, Body: note}
		if err := addComment(ctx, report, comment, true); err != nil {
			return err
		}
		commentID = comment.ID
		reopened.Properties = new(db.NewJSON(models.ActivityProperties{CommentID: commentID}))
	}
	if err := changeStatus(ctx, report, models.StatusInReview, report.Reporter, 0); err != nil {
		return err
	}
	// After the change of status, which clears the answer.
	if err := storeAnswer(ctx, report, models.AnswerNotFixed, reopened); err != nil {
		return err
	}

	return tell(ctx, events.Reopened{ReportID: report.ID, CommentID: commentID})
}

func storeAnswer(ctx context.Context, report *models.Report, answer models.Answer, line models.Activity) error {
	err := model.Update(ctx, report, db.Values{"reporter_answer": answer, "reporter_answered_at": date.Now(ctx)})
	if err != nil {
		return err
	}
	line.ReportID, line.Actor = report.ID, report.Reporter

	return model.Create(ctx, &line)
}
