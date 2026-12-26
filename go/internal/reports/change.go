package reports

import (
	"context"
	"errors"
	"fmt"
	"net/url"
	"unicode/utf8"

	laravel "go.laravel.com"
	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/event"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// ErrReopened is for a move from a screen that still shows the report as resolved, although its reporter
// has answered since that the problem is still there.
var ErrReopened = errors.New("reports: the reporter has reopened the report")

// Move is a change of status. Shown is what the person was looking at, and is empty when that doesn't matter.
type Move struct {
	To    models.Status
	Shown models.Status
	Place Place
}

// ChangeStatus also discards the prepared reply of a report that it ends.
func ChangeStatus(ctx context.Context, id int64, move Move, actor models.UserRef) error {
	work := func(ctx context.Context) error {
		return change(ctx, id, func(ctx context.Context, report *models.Report) error {
			notFixed := report.ReporterAnswer != nil && *report.ReporterAnswer == models.AnswerNotFixed
			if move.Shown == models.StatusResolved && report.Status != models.StatusResolved && notFixed {
				return ErrReopened
			}
			// A new place in the column that the report has left meanwhile.
			if move.Place.isGiven() && move.Shown == move.To && report.Status != move.To {
				return nil
			}
			if err := move.Place.take(ctx, id, move.To); err != nil {
				return err
			}
			if !move.To.Open() {
				if err := discardWaiting(ctx, id); err != nil {
					return err
				}
			}

			return changeStatus(ctx, report, move.To, actor, 0)
		})
	}
	if move.To.Open() {
		return work(ctx)
	}

	return withReplyLock(ctx, id, work)
}

func changeStatus(ctx context.Context, report *models.Report, to models.Status, actor models.UserRef, commentID int64) error {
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
		ReportID:  report.ID,
		From:      events.Status(from),
		To:        events.Status(to),
		ActorID:   string(actor.ID),
		CommentID: commentID,
	})
}

// SetPriority takes nil for none.
func SetPriority(ctx context.Context, id int64, priority *models.Priority, actor models.UserRef) error {
	return change(ctx, id, func(ctx context.Context, report *models.Report) error {
		var from, to models.Priority
		if report.Priority != nil {
			from = *report.Priority
		}
		if priority != nil {
			to = *priority
		}
		if from == to {
			return nil
		}
		if err := model.Update(ctx, report, db.Values{"priority": priority}); err != nil {
			return err
		}

		return model.Create(ctx, &models.Activity{
			ReportID:   id,
			Actor:      actor,
			Action:     models.ActionPriorityChanged,
			Properties: new(db.NewJSON(models.ActivityProperties{From: string(from), To: string(to)})),
		})
	})
}

// Assign gives the report to nobody when the assignee is the zero UserRef.
func Assign(ctx context.Context, id int64, assignee, actor models.UserRef) error {
	return change(ctx, id, func(ctx context.Context, report *models.Report) error {
		if err := model.Update(ctx, report, db.Values{"assignee": assignee}); err != nil {
			return err
		}

		return model.Create(ctx, &models.Activity{
			ReportID:   id,
			Actor:      actor,
			Action:     models.ActionAssigned,
			Properties: new(db.NewJSON(models.ActivityProperties{Assignee: new(models.Assignee(assignee))})),
		})
	})
}

// AddComment stores the comment with its attachments. A public one is news for the reporter.
func AddComment(ctx context.Context, comment *models.Comment) error {
	return change(ctx, comment.ReportID, func(ctx context.Context, report *models.Report) error {
		if comment.AuthorRole == models.RoleReporter {
			if err := report.AllowReporter(comment.Author); err != nil {
				return err
			}
		}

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

const maxPullRequestLength = 2048

var ErrPullRequest = fmt.Errorf("reports: a pull request needs an https address of at most %d characters", maxPullRequestLength)

func LinkPullRequest(ctx context.Context, id int64, address string) error {
	// Developers open it from the board, so nothing in it may hide where it leads.
	parsed, err := url.Parse(address)
	if err != nil || utf8.RuneCountInString(address) > maxPullRequestLength || parsed.Scheme != "https" || parsed.Hostname() == "" || parsed.User != nil {
		return ErrPullRequest
	}

	// One key in one statement, so that the other references of the report are never written back as they were.
	_, err = model.Query[models.Report]().WhereEq("id", id).
		Update(ctx, db.Values{"external_refs->pr_url": address})
	if err != nil {
		return fmt.Errorf("reports: linking a pull request to report %d: %w", id, err)
	}

	return nil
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
		// The change is saved, so it is told even when the browser that made it has gone.
		if err := event.Dispatch(context.WithoutCancel(ctx), happened); err != nil {
			laravel.Report(ctx, err)
		}

		return nil
	})
}
