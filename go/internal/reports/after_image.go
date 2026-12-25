package reports

import (
	"context"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/hex"
	"errors"
	"time"

	"go.laravel.com/date"
	"go.laravel.com/model"
	"go.laravel.com/str"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// ImageWait is how long a prepared reply waits for the image that shows the fix.
const ImageWait = 10 * time.Minute

// ErrNoImageExpected is for a token that is wrong, late or used.
var ErrNoImageExpected = errors.New("reports: no reply waits for this image")

// ExpectImage gives a token for one upload. The reply is a draft again, as a developer has to see it with its image.
func (p PreparedReplies) ExpectImage(ctx context.Context, reply models.PreparedReply) (string, error) {
	token := str.Random(40)
	err := changeReply(ctx, reply, nil, func(ctx context.Context, _ *models.Report, reply *models.PreparedReply) error {
		values := draft()
		values["upload_token_hash"] = hashOf(token)
		values["upload_expires_at"] = date.Now(ctx).Add(ImageWait)

		return model.Update(ctx, reply, values)
	})

	return token, err
}

// AwaitsImage tells whether the token is good for an image of the reply.
func AwaitsImage(ctx context.Context, reply models.PreparedReply, token string) bool {
	return reply.State == models.ReplyDraft &&
		reply.UploadTokenHash != nil && reply.UploadExpiresAt != nil &&
		reply.UploadExpiresAt.After(date.Now(ctx)) &&
		subtle.ConstantTimeCompare([]byte(*reply.UploadTokenHash), []byte(hashOf(token))) == 1
}

// AddImage uses the token up. The upload has passed the rules for images.
func (p PreparedReplies) AddImage(ctx context.Context, reply models.PreparedReply, token string, upload *web.Upload, storage files.Storage) error {
	return withReplyLock(ctx, reply.ReportID, func(ctx context.Context) error {
		if _, err := awaiting(ctx, reply.ID, token); err != nil {
			return err
		}

		return storage.Save(ctx, upload, reply.ReportID, func(ctx context.Context, written []models.Attachment) error {
			return change(ctx, reply.ReportID, func(ctx context.Context, _ *models.Report) error {
				// The lock may have ended while a slow disk wrote, and a person may have approved the reply without its image.
				reply, err := awaiting(ctx, reply.ID, token)
				if err != nil {
					return err
				}

				return putImage(ctx, &reply, written[0], "after."+upload.Extension())
			})
		})
	})
}

func awaiting(ctx context.Context, replyID int64, token string) (models.PreparedReply, error) {
	reply, err := model.Find[models.PreparedReply](ctx, replyID)
	if err == nil && !AwaitsImage(ctx, reply, token) {
		err = ErrNoImageExpected
	}

	return reply, err
}

// putImage takes the name under which the reporter downloads the image, so an agent doesn't choose it.
func putImage(ctx context.Context, reply *models.PreparedReply, image models.Attachment, name string) error {
	before := reply.Image()
	values := noImage()
	values["image_disk"], values["image_path"], values["image_name"] = image.Disk, image.Path, name
	values["image_mime"], values["image_size"] = image.MIME, image.Size
	if err := model.Update(ctx, reply, values); err != nil || before == nil {
		return err
	}

	return removeAfterCommit(ctx, *before)
}

func hashOf(token string) string {
	sum := sha256.Sum256([]byte(token))

	return hex.EncodeToString(sum[:])
}
