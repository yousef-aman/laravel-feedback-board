package documents

import (
	"context"
	"slices"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

// ForDevelopers builds what only developers see.
type ForDevelopers struct {
	Replies reports.PreparedReplies
}

// cover is the first picture of the report itself. One that is only downloaded, for its name, leaves no cover.
func cover(ctx context.Context, attachments []models.Attachment) (*File, error) {
	types := files.ImageTypes()
	i := slices.IndexFunc(attachments, func(file models.Attachment) bool {
		return file.CommentID == nil && file.MIME != nil && slices.Contains(types, *file.MIME)
	})
	if i < 0 || !files.IsImage(attachments[i]) {
		return nil, nil
	}
	document, err := NewFile(ctx, attachments[i])
	if err != nil {
		return nil, err
	}

	return &document, nil
}
