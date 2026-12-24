package handlers

import (
	"context"
	"strconv"
	"strings"

	"go.laravel.com/lang"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/once"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

// NewComment takes the comment of a request: a text, an image, or both.
type NewComment struct {
	Files files.Storage
	Texts *texts.Catalog
	Once  once.Guard
}

// Store makes the comment once for each Idempotency-Key, and never without its image.
// Only a developer says whether it is internal.
func (h NewComment) Store(r *web.Request, report models.Report, role models.Role) (*models.Comment, error) {
	body, image, err := h.content(r)
	if err != nil {
		return nil, err
	}
	comment := &models.Comment{ReportID: report.ID, Author: people.From(r).Ref, AuthorRole: role, Body: body}
	purpose := "reply:"
	if role == models.RoleDeveloper {
		purpose = "comment:"
		if comment.IsInternal, err = internal(r); err != nil {
			return nil, err
		}
	}

	return h.Once.Create(r, purpose+strconv.FormatInt(report.ID, 10), func(ctx context.Context, remember once.Remember) (*models.Comment, error) {
		return comment, h.Files.Save(ctx, image, report.ID, func(ctx context.Context, written []models.Attachment) error {
			comment.Attachments = written
			if err := reports.AddComment(ctx, comment); err != nil {
				return err
			}

			return remember(ctx, comment.ID)
		})
	})
}

func (h NewComment) content(r *web.Request) (body string, image *web.Upload, err error) {
	var form struct {
		File *web.Upload `json:"file"`
		Body string      `json:"body"`
	}
	err = r.ValidateInto(&form,
		rule.Field(&form.File, h.Files.Policy.Images().Rules()...),
		rule.Field(&form.Body, api.Text, rule.Max(maxTextLength)),
	)
	// Not a rule of the text, so that a refused image is the only error of a comment without a text.
	if err == nil && form.File == nil && strings.TrimSpace(form.Body) == "" {
		var invalid validation.Errors
		invalid.Add("body", h.Texts.In(lang.Locale(r)).Get("composer.empty"))
		err = &web.InputError{Fields: invalid}
	}

	return form.Body, form.File, err
}

func internal(r *web.Request) (bool, error) {
	var form struct {
		Internal bool `json:"internal"`
	}
	err := r.ValidateInto(&form, rule.Field(&form.Internal, rule.Required))

	return form.Internal, err
}
