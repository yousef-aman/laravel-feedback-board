// Package notifications writes to reporters and developers about what happened to a report.
package notifications

import (
	"context"
	"errors"
	"fmt"
	"maps"
	"slices"
	"strings"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/notification"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

const (
	kindNew           = "new"
	kindReporterReply = "reporter_reply"
	kindReopened      = "reopened"
	kindReply         = "reply"
	kindResolved      = "resolved"
	kindClosed        = "closed"
	kindDeclined      = "declined"
)

// Sender sends one mail for one act, and none to the person who did it.
type Sender struct {
	Texts    *texts.Catalog
	People   people.Directory
	UserType string
	// Developers gives those who hear about the reporters.
	Developers func(ctx context.Context) ([]people.Person, error)
}

func (s Sender) Listeners() []laravel.Listener {
	return []laravel.Listener{
		laravel.Listen(s.created),
		laravel.Listen(s.replied),
		laravel.Listen(s.statusChanged),
		laravel.Listen(s.reopened),
	}
}

func (s Sender) created(ctx context.Context, e events.Created) error {
	s.later(ctx, e.ReportID, func(_ context.Context, report models.Report) (letter, error) {
		return letter{kind: kindNew, actor: report.Reporter}, nil
	})

	return nil
}

func (s Sender) replied(ctx context.Context, e events.Replied) error {
	if e.Internal || e.Quiet {
		return nil
	}
	s.later(ctx, e.ReportID, func(ctx context.Context, _ models.Report) (letter, error) {
		comment, err := model.Find[models.Comment](ctx, e.CommentID)
		kind := kindReply
		if comment.AuthorRole == models.RoleReporter {
			kind = kindReporterReply
		}

		return letter{kind: kind, quote: new(plainBody(comment)), actor: comment.Author}, err
	})

	return nil
}

func (s Sender) statusChanged(ctx context.Context, e events.StatusChanged) error {
	kind := ""
	switch to := models.Status(e.To); {
	case to == models.StatusResolved:
		kind = kindResolved
	case !models.Status(e.From).Open():
		// A finished report is only filed away.
	case to == models.StatusClosed:
		kind = kindClosed
	case to == models.StatusDeclined:
		kind = kindDeclined
	}
	if kind == "" {
		return nil
	}
	s.later(ctx, e.ReportID, func(ctx context.Context, _ models.Report) (letter, error) {
		quote, err := bodyOf(ctx, e.CommentID)

		return letter{kind: kind, quote: quote, actor: models.NewUserRef(s.UserType, e.ActorID)}, err
	})

	return nil
}

func (s Sender) reopened(ctx context.Context, e events.Reopened) error {
	s.later(ctx, e.ReportID, func(ctx context.Context, report models.Report) (letter, error) {
		quote, err := bodyOf(ctx, e.CommentID)

		return letter{kind: kindReopened, quote: quote, actor: report.Reporter}, err
	})

	return nil
}

func plainBody(comment models.Comment) string {
	return comment.Format().Plain(comment.Body)
}

func bodyOf(ctx context.Context, commentID int64) (*string, error) {
	if commentID == 0 {
		return nil, nil
	}
	comment, err := model.Find[models.Comment](ctx, commentID)

	return new(plainBody(comment)), err
}

// later sends in the background, so that nobody waits for the mail server and no queue worker is needed.
func (s Sender) later(ctx context.Context, reportID int64, write func(ctx context.Context, report models.Report) (letter, error)) {
	laravel.Background(ctx, func(ctx context.Context) error {
		// A copy of the database may not have the change yet.
		err := s.write(db.Writer(ctx), reportID, write)
		// What is gone meanwhile needs no mail.
		if err == nil || db.IsNotFound(err) {
			return nil
		}

		return fmt.Errorf("notifications: writing about report %d: %w", reportID, err)
	})
}

func (s Sender) write(ctx context.Context, reportID int64, write func(ctx context.Context, report models.Report) (letter, error)) error {
	report, err := model.Find[models.Report](ctx, reportID)
	if err != nil {
		return err
	}
	letter, err := write(ctx, report)
	if err != nil {
		return err
	}
	letter.report, letter.texts = report, s.Texts

	return s.send(ctx, letter)
}

func (s Sender) send(ctx context.Context, letter letter) error {
	readers, err := s.readers(ctx, letter)
	if err != nil || len(readers) == 0 {
		return err
	}
	found, err := s.People.Find(ctx, []models.UserRef{letter.actor})
	if err != nil {
		return err
	}

	var failed []error
	done := map[string]bool{"": true, addressKey(found[letter.actor].Email): true}
	for _, person := range readers {
		key := addressKey(person.Email)
		if done[key] || person.Ref.ID != "" && person.Ref == letter.actor {
			continue
		}
		done[key] = true
		// Each on its own, as one wrong address must not cost the others their mail.
		failed = append(failed, notification.Send(ctx, letter, reader(person)))
	}

	return errors.Join(failed...)
}

func (s Sender) readers(ctx context.Context, letter letter) ([]people.Person, error) {
	if letter.forDevelopers() {
		return s.Developers(ctx)
	}
	found, err := s.People.Find(ctx, []models.UserRef{letter.report.Reporter})

	return slices.Collect(maps.Values(found)), err
}

func addressKey(email string) string {
	return strings.ToLower(strings.TrimSpace(email))
}
