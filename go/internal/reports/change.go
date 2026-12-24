package reports

import (
	"context"
	"fmt"

	laravel "go.laravel.com"
	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/event"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

func changeStatus(ctx context.Context, report *models.Report, to models.Status, actor models.UserRef, replyID int64) error {
	from := report.Status
	if from == to {
		return nil
	}

	now := date.Now(ctx)
	values := db.Values{"status": to, "reporter_activity_at": now}
	switch {
	case to == models.StatusResolved:
		values["resolved_at"] = now
	case to.Open():
		values["resolved_at"] = nil
	}
	// An answer belongs to one resolution.
	if to == models.StatusResolved || to.Open() && !from.Open() {
		values["reporter_answer"], values["reporter_answered_at"] = nil, nil
	}
	if err := model.Update(ctx, report, values); err != nil {
		return err
	}

	err := model.Create(ctx, &models.Activity{
		ReportID:   report.ID,
		Actor:      actor,
		Action:     models.ActionStatusChanged,
		FromStatus: &from,
		ToStatus:   &to,
	})
	if err != nil {
		return err
	}

	return tell(ctx, events.StatusChanged{
		ReportID: report.ID,
		From:     string(from),
		To:       string(to),
		ActorID:  string(actor.ID),
		ReplyID:  replyID,
	})
}

// AddComment stores the comment with its attachments. A public one is news for the reporter.
func AddComment(ctx context.Context, comment *models.Comment) error {
	return change(ctx, comment.ReportID, func(ctx context.Context, report *models.Report) error {
		return addComment(ctx, report, comment, false)
	})
}

func addComment(ctx context.Context, report *models.Report, comment *models.Comment, quiet bool) error {
	if !comment.IsInternal {
		if err := model.Update(ctx, report, db.Values{"reporter_activity_at": date.Now(ctx)}); err != nil {
			return err
		}
	}
	if err := model.Create(ctx, comment); err != nil {
		return err
	}
	for i := range comment.Attachments {
		file := &comment.Attachments[i]
		file.ReportID, file.CommentID = report.ID, &comment.ID
		if err := model.Create(ctx, file); err != nil {
			return err
		}
	}

	err := model.Create(ctx, &models.Activity{
		ReportID:   report.ID,
		Actor:      comment.Author,
		Action:     models.ActionReplied,
		Properties: new(db.NewJSON(models.ActivityProperties{IsInternal: comment.IsInternal})),
	})
	if err != nil {
		return err
	}

	return tell(ctx, events.Replied{
		ReportID:  report.ID,
		CommentID: comment.ID,
		Internal:  comment.IsInternal,
		Quiet:     quiet,
	})
}

// change gives work the report as it is now, and nobody else can change it meanwhile.
func change(ctx context.Context, id int64, work func(ctx context.Context, report *models.Report) error) error {
	err := db.Transaction(ctx, func(ctx context.Context) error {
		report, err := model.Query[models.Report]().LockForUpdate().Find(ctx, id)
		if err != nil {
			return err
		}

		return work(ctx, &report)
	})
	if err != nil {
		return fmt.Errorf("reports: changing report %d: %w", id, err)
	}

	return nil
}

// tell dispatches an event after the commit. A listener that fails keeps no other event from being heard.
func tell(ctx context.Context, happened any) error {
	return db.AfterCommit(ctx, func(ctx context.Context) error {
		if err := event.Dispatch(ctx, happened); err != nil {
			laravel.Report(ctx, err)
		}

		return nil
	})
}
