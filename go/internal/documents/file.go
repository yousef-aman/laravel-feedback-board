// Package documents builds what the API shows of the rows. Every field is named here, so that nothing else gets out.
package documents

import (
	"context"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

type File struct {
	ID        int64    `json:"id"`
	Name      string   `json:"name"`
	URL       string   `json:"url"`
	IsImage   bool     `json:"image"`
	Size      int64    `json:"size"`
	Key       *string  `json:"key"`
	CreatedAt api.Time `json:"created_at"`
}

func NewFile(ctx context.Context, file models.Attachment) (File, error) {
	url, err := links.File(ctx, file.ID)
	if err != nil {
		return File{}, err
	}

	return File{
		ID:        file.ID,
		Name:      file.OriginalName,
		URL:       url,
		IsImage:   files.IsImage(file),
		Size:      file.Size,
		Key:       file.InlineKey,
		CreatedAt: api.Time(file.CreatedAt),
	}, nil
}

func newFiles(ctx context.Context, found []models.Attachment) ([]File, error) {
	documents := make([]File, len(found))
	for i, file := range found {
		document, err := NewFile(ctx, file)
		if err != nil {
			return nil, err
		}
		documents[i] = document
	}

	return documents, nil
}
