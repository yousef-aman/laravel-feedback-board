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

var ErrFull = errors.New("files: there is no room for another file")

type Storage struct {
	Policy        Policy
	Disk          string
	Directory     string
	StripMetadata bool
}

// AddToReport takes an upload that has passed the rules of the policy. The key is empty for a file beside the text.
func (s Storage) AddToReport(ctx context.Context, upload *web.Upload, key string, report models.Report) (*models.Attachment, error) {
	return s.add(ctx, upload, key, report.ID, nil, &report.Reporter)
}

// AddToComment takes an upload that has passed the rules of the policy for images. The key is empty for an image beside
// the text.
func (s Storage) AddToComment(ctx context.Context, upload *web.Upload, key string, comment models.Comment) (*models.Attachment, error) {
	var reporter *models.UserRef
	if comment.AuthorRole == models.RoleReporter {
		reporter = &comment.Author
	}

	return s.add(ctx, upload, key, comment.ReportID, &comment.ID, reporter)
}

// add needs the reporter when it is they who send the file.
func (s Storage) add(ctx context.Context, upload *web.Upload, key string, reportID int64, commentID *int64, reporter *models.UserRef) (*models.Attachment, error) {
	var file *models.Attachment
	err := s.Save(ctx, upload, reportID, func(ctx context.Context, written []models.Attachment) error {
		// One upload at a time: two at once would both count the files before the other's.
		report, err := model.Query[models.Report]().LockForUpdate().Find(ctx, reportID)
		if err != nil {
			return err
		}
		if reporter != nil {
			if err := report.AllowReporter(*reporter); err != nil {
				return err
			}
		}
		count, err := model.Query[models.Attachment]().
			WhereEq("feedback_item_id", reportID).WhereEq("feedback_comment_id", commentID).Count(ctx)
		if err != nil {
			return err
		}
		if count >= s.Policy.MaxFiles {
			return ErrFull
		}
		file = &written[0]
		file.CommentID = commentID
		ShowInline(file, key)

		return model.Create(ctx, file)
	})
	if err != nil {
		return nil, fmt.Errorf("files: saving a file of report %d: %w", reportID, err)
	}

	return file, nil
}

// Save writes an upload to the disk, then runs save in a transaction with the row that it has to create. Without an
// upload there is no row. When nothing was saved, the file goes again.
func (s Storage) Save(ctx context.Context, upload *web.Upload, reportID int64, save func(ctx context.Context, written []models.Attachment) error) error {
	if upload == nil {
		return db.Transaction(ctx, func(ctx context.Context) error { return save(ctx, nil) })
	}
	// The disk comes first, as a slow one would keep rows locked.
	file, err := s.write(ctx, upload, reportID)
	if err != nil {
		// Out of time, the app may only have missed the answer of a disk that has the file.
		if file != nil && ctx.Err() != nil {
			s.discard(ctx, *file)
		}

		return fmt.Errorf("files: writing a file of report %d: %w", reportID, err)
	}

	err = db.Transaction(ctx, func(ctx context.Context) error { return save(ctx, []models.Attachment{*file}) })
	if err != nil {
		s.discard(ctx, *file)
	}

	return err
}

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

func (s Storage) discard(ctx context.Context, file models.Attachment) {
	discarding, cancel := context.WithTimeout(context.WithoutCancel(ctx), removalTime)
	defer cancel()
	if err := removeUnsaved(discarding, file); err != nil {
		laravel.Report(ctx, fmt.Errorf("files: removing %s, which belongs to no report: %w", file.Path, err))
	}
}

func removeUnsaved(ctx context.Context, file models.Attachment) error {
	// A commit can succeed although its answer got lost, and that row needs its file.
	saved, err := model.Query[models.Attachment]().WhereEq("path", file.Path).Exists(db.Writer(ctx))
	if err != nil || saved {
		return err
	}
	saved, err = model.Query[models.PreparedReply]().WhereEq("image_path", file.Path).Exists(db.Writer(ctx))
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
