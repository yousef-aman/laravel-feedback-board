package handlers

import (
	"errors"
	"fmt"
	"mime"
	"net/http"
	"strconv"
	"strings"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/date"
	"go.laravel.com/lang"
	"go.laravel.com/model"
	"go.laravel.com/storage"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/documents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

type Attachments struct {
	Files files.Storage
	Texts *texts.Catalog
}

type storedFile struct {
	ID   int64  `json:"id"`
	Name string `json:"name"`
	Size int64  `json:"size"`
}

func (h Attachments) Store(r *web.Request) *web.Response {
	report, err := ownReport(r)
	if err != nil {
		return web.Fail(err)
	}
	if date.Now(r).After(reports.FilesUntil(report.CreatedAt)) {
		return web.Fail(&api.Refusal{Code: "expired", Message: "The window for adding files to this report has closed."})
	}

	upload, err := uploadOf(r, h.Files.Policy)
	if err != nil {
		return web.Fail(err)
	}
	file, err := h.Files.AddToReport(r, upload, report)
	if err != nil {
		return h.refuse(r, err)
	}

	return api.Answer(storedFile{ID: file.ID, Name: file.OriginalName, Size: file.Size}).WithStatus(http.StatusCreated)
}

// StoreForComment takes the images after a comment's first.
func (h Attachments) StoreForComment(r *web.Request) *web.Response {
	comment, err := model.Query[models.Comment]().With("report").FromRoute(r)
	if err != nil {
		return web.Fail(err)
	}
	if err := auth.Allow(reports.MayAddImages(people.From(r), comment)); err != nil {
		return web.Fail(err)
	}
	if date.Now(r).After(reports.FilesUntil(comment.CreatedAt)) {
		return web.Fail(&api.Refusal{Code: "expired", Message: h.Texts.In(lang.Locale(r)).Get("composer.images_failed")})
	}

	upload, err := uploadOf(r, h.Files.Policy.Images())
	if err != nil {
		return web.Fail(err)
	}
	file, err := h.Files.AddToComment(r, upload, comment)
	if err != nil {
		return h.refuse(r, err)
	}
	document, err := documents.NewFile(r, *file)
	if err != nil {
		return web.Fail(err)
	}

	return api.Answer(document).WithStatus(http.StatusCreated)
}

func uploadOf(r *web.Request, policy files.Policy) (*web.Upload, error) {
	var form struct {
		File *web.Upload `json:"file"`
	}
	err := r.ValidateInto(&form, rule.Field(&form.File, append(policy.Rules(), rule.Required)...))

	return form.File, err
}

func (h Attachments) refuse(r *web.Request, err error) *web.Response {
	if errors.Is(err, files.ErrFull) {
		return web.Invalid("file", h.fullMessage(r))
	}

	return web.Fail(err)
}

func (h Attachments) fullMessage(r *web.Request) string {
	return h.Texts.In(lang.Locale(r)).Get("form.max_files_reached", "count", strconv.Itoa(h.Files.Policy.MaxFiles))
}

func (h Attachments) Show(r *web.Request) *web.Response {
	file, err := model.Query[models.Attachment]().With("report", "comment").FromRoute(r)
	if err != nil {
		return web.Fail(err)
	}
	if err := auth.Allow(reports.MayOpen(people.From(r), file)); err != nil {
		return web.Fail(err)
	}

	disk, err := diskOf(r, file.Disk)
	if err != nil {
		return web.Fail(err)
	}
	if !files.IsImage(file) {
		return web.DiskDownload(disk, file.Path, file.OriginalName).WithHeader("Cache-Control", "private, no-cache")
	}

	return web.DiskFile(disk, file.Path).
		WithHeader("Content-Type", strings.ToLower(*file.MIME)).
		WithHeader("Content-Disposition", mime.FormatMediaType("inline", map[string]string{"filename": file.OriginalName})).
		Then(imageHeaders)
}

func diskOf(r *web.Request, name string) (*storage.Disk, error) {
	disk, err := files.Disk(r, name)
	if err != nil {
		// Nobody can open the file, so whoever runs the app has to hear of it.
		laravel.Report(r, fmt.Errorf("handlers: opening a file on the disk %s: %w", name, err))

		return nil, &web.Error{Status: http.StatusNotFound, Err: err}
	}

	return disk, nil
}

// imageHeaders come after the framework's own, which would keep the image from showing.
func imageHeaders(_ *web.Request, res *web.Response) error {
	res.Header.Set("Content-Security-Policy", "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox")
	res.Header.Set("Cache-Control", "private, max-age=3600")

	return nil
}
