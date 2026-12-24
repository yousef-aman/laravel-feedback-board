package handlers

import (
	"context"
	"fmt"
	"net/http"

	"go.laravel.com/lang"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/documents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/once"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

// boardComment is a text, an image, or both.
type boardComment struct {
	File     *web.Upload `json:"file"`
	Body     string      `json:"body"`
	Internal bool        `json:"internal"`

	images []validation.Rule
	empty  string
}

func (f *boardComment) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.File, rule.When(f.File != nil, f.images...)),
		rule.Field(&f.Body, rule.When(f.File == nil, rule.Required.Message(f.empty)), api.Text, rule.Max(16000)),
		rule.Field(&f.Internal, rule.Required),
	)
}

type commentCreated struct {
	CommentID int64                      `json:"comment_id"`
	Report    *documents.DeveloperReport `json:"report"`
}

func (h Board) Comment(r *web.Request) *web.Response {
	report, err := model.FromRoute[models.Report](r)
	if err != nil {
		return web.Fail(err)
	}
	form := boardComment{
		images: h.Files.Policy.Images().Rules(),
		empty:  h.Texts.In(lang.Locale(r)).Get("composer.empty"),
	}
	if err := r.ValidateInto(&form); err != nil {
		return web.Fail(err)
	}

	purpose := fmt.Sprintf("comment:%d", report.ID)
	comment, err := h.Once.Create(r, purpose, func(ctx context.Context, remember once.Remember) (*models.Comment, error) {
		comment := &models.Comment{
			ReportID:   report.ID,
			Author:     people.From(r).Ref,
			AuthorRole: models.RoleDeveloper,
			Body:       form.Body,
			IsInternal: form.Internal,
		}
		err := h.Files.Save(ctx, form.File, report.ID, func(ctx context.Context, written []models.Attachment) error {
			comment.Attachments = written
			if err := reports.AddComment(ctx, comment); err != nil {
				return err
			}

			return remember(ctx, comment.ID)
		})

		return comment, err
	})
	if err != nil {
		return web.Fail(err)
	}
	document, err := h.current(r, report.ID)
	if err != nil {
		return web.Fail(err)
	}

	return api.Answer(commentCreated{CommentID: comment.ID, Report: document}).WithStatus(http.StatusCreated)
}
