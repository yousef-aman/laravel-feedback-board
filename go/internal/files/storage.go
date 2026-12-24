package files

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"path"
	"strconv"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/storage"
	"go.laravel.com/str"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/imagemeta"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

var ErrFull = errors.New("files: the report has no room for another file")

type Storage struct {
	Policy        Policy
	Disk          string
	Directory     string
	StripMetadata bool
}

// Add takes an upload that has passed the rules of the policy.
func (s Storage) Add(ctx context.Context, upload *web.Upload, report models.Report) (*models.Attachment, error) {
	file, err := s.write(ctx, upload, report.ID)
	if err != nil {
		return nil, fmt.Errorf("files: writing a file of report %d: %w", report.ID, err)
	}

	err = db.Transaction(ctx, func(ctx context.Context) error {
		// One upload at a time: two at once would both count the files before the other's.
		if _, err := model.Query[models.Report]().LockForUpdate().Find(ctx, report.ID); err != nil {
			return err
		}
		count, err := model.Query[models.Attachment]().
			WhereEq("feedback_item_id", report.ID).WhereNull("feedback_comment_id").Count(ctx)
		if err != nil {
			return err
		}
		if count >= s.Policy.MaxFiles {
			return ErrFull
		}

		return model.Create(ctx, file)
	})
	if err != nil {
		if left := s.discard(ctx, file); left != nil {
			laravel.Report(ctx, fmt.Errorf("files: removing %s, which belongs to no report: %w", file.Path, left))
		}

		return nil, fmt.Errorf("files: saving a file of report %d: %w", report.ID, err)
	}

	return file, nil
}

// write comes before the transaction, as a slow disk would keep rows locked.
func (s Storage) write(ctx context.Context, upload *web.Upload, reportID int64) (*models.Attachment, error) {
	opened, err := upload.Open()
	if err != nil {
		return nil, err
	}
	defer opened.Close()
	content, size, err := s.content(upload, opened)
	if err != nil {
		return nil, err
	}

	name := str.Random(40)
	if extension := upload.Extension(); extension != "" {
		name += "." + extension
	}
	file := &models.Attachment{
		ReportID:     reportID,
		Disk:         s.Disk,
		Path:         path.Join(s.Directory, strconv.FormatInt(reportID, 10), name),
		OriginalName: storedName(upload.Name),
		MIME:         new(upload.ContentType()),
		Size:         size,
	}

	return file, storage.From(ctx).Disk(file.Disk).WriteStream(ctx, file.Path, content)
}

func (s Storage) content(upload *web.Upload, opened *os.File) (io.Reader, int64, error) {
	if !s.StripMetadata || !imagemeta.Reads(upload.ContentType()) {
		return opened, upload.Size, nil
	}
	image, err := io.ReadAll(opened)
	if err != nil {
		return nil, 0, err
	}
	image = imagemeta.Strip(image)

	return bytes.NewReader(image), int64(len(image)), nil
}

func (s Storage) discard(ctx context.Context, file *models.Attachment) error {
	ctx = context.WithoutCancel(ctx)
	// A commit can succeed although its answer got lost, and that row needs its file.
	saved, err := model.Query[models.Attachment]().WhereEq("path", file.Path).Exists(db.Writer(ctx))
	if err != nil || saved {
		return err
	}

	return storage.From(ctx).Disk(file.Disk).Delete(ctx, file.Path)
}

const (
	maxNameLength      = 255
	maxExtensionLength = 20
)

// storedName shortens a name before its extension, by which an image is known.
func storedName(name string) string {
	name = api.Clean(name)
	characters := []rune(name)
	if len(characters) <= maxNameLength {
		return name
	}
	extension := []rune(path.Ext(name))
	extension = extension[:min(len(extension), maxExtensionLength)]

	return string(characters[:maxNameLength-len(extension)]) + string(extension)
}
