// Package reports holds the rules of a report's life.
package reports

import (
	"context"
	"fmt"

	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
)

// Access is empty for someone who has nothing to do here.
type Access string

const (
	AccessForm    Access = "form"    // sends reports, and follows them
	AccessReports Access = "reports" // follows the reports sent earlier
)

func AccessOf(ctx context.Context, person *people.Person) (Access, error) {
	if person == nil {
		return "", nil
	}
	if person.MayReport {
		return AccessForm, nil
	}

	exists, err := model.Query[models.Report]().Scope(models.ReportedBy(person.Ref)).Exists(ctx)
	if err != nil {
		return "", fmt.Errorf("reports: looking for earlier reports: %w", err)
	}
	if !exists {
		return "", nil
	}

	return AccessReports, nil
}

func MayRead(person people.Person, report models.Report) bool {
	return report.Reporter == person.Ref || person.Developer
}

// MayAddImages is for the author alone, while they may still write such a comment. It needs the comment with its report.
func MayAddImages(person people.Person, comment models.Comment) bool {
	if comment.Author != person.Ref {
		return false
	}
	if comment.AuthorRole == models.RoleReporter {
		return comment.Report != nil && MayRead(person, *comment.Report)
	}

	return person.Developer
}

// MayEdit is for the author alone too, and not for what their agent wrote.
func MayEdit(person people.Person, comment models.Comment) bool {
	return comment.WrittenBy(person.Ref) && MayAddImages(person, comment)
}

// MayOpen needs the file with its report and its comment. A file without its comment counts as an internal one.
func MayOpen(person people.Person, file models.Attachment) bool {
	internal := file.CommentID != nil && (file.Comment == nil || file.Comment.IsInternal)
	if internal {
		return person.Developer
	}

	return file.Report != nil && MayRead(person, *file.Report)
}
