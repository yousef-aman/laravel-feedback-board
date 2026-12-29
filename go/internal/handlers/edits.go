package handlers

import (
	"context"
	"errors"
	"unicode/utf8"

	"go.laravel.com/auth"
	"go.laravel.com/lang"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/documents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

// Edits is for people who change what they wrote themselves.
type Edits struct {
	Texts *texts.Catalog
}

type reportEdit struct {
	Title       string        `json:"title"`
	Description *string       `json:"description"`
	Format      models.Format `json:"format"`
	// EditedAt is that of the text that they started from.
	EditedAt *string `json:"edited_at"`
}

func (h Edits) Report(r *web.Request) *web.Response {
	report, err := ownReport(r)
	if err != nil {
		return web.Fail(err)
	}
	stored := ""
	if report.Description != nil {
		stored = *report.Description
	}
	var form reportEdit
	err = r.ValidateInto(&form,
		rule.Field(&form.Title, rule.Required, api.Text, rule.Max(maxTitleLength)),
		rule.Field(&form.Description, rule.Present, api.Text, lengthFrom(stored)),
		rule.Field(&form.Format, rule.Required, rule.In(models.Formats...)),
		rule.Field(&form.EditedAt, rule.Present),
	)
	if err != nil {
		return web.Fail(err)
	}
	edit := reports.Edit{Title: form.Title, Text: form.Description, Format: form.Format, Seen: seen(form.EditedAt)}
	err = reports.EditReport(r, report.ID, edit, people.From(r).Ref)

	return edited(h, r, err, report.ID, documents.EditedReportOf)
}

type commentEdit struct {
	Body     string        `json:"body"`
	Format   models.Format `json:"format"`
	EditedAt *string       `json:"edited_at"`
}

func (h Edits) Comment(r *web.Request) *web.Response {
	comment, err := model.Query[models.Comment]().With("report").FromRoute(r)
	if err != nil {
		return web.Fail(err)
	}
	if err := auth.Allow(reports.MayEdit(people.From(r), comment)); err != nil {
		return web.Fail(err)
	}
	form, err := h.commentEdit(r, comment)
	if err != nil {
		return web.Fail(err)
	}
	edit := reports.Edit{Text: &form.Body, Format: form.Format, Seen: seen(form.EditedAt)}
	err = reports.EditComment(r, comment, edit, people.From(r).Ref)

	return edited(h, r, err, comment.ID, documents.EditedCommentOf)
}

func (h Edits) commentEdit(r *web.Request, comment models.Comment) (commentEdit, error) {
	var form commentEdit
	// An image beside the text can stand alone, as in a new comment.
	alone, err := model.Query[models.Attachment]().
		WhereEq("feedback_comment_id", comment.ID).WhereNull("inline_key").Exists(r)
	if err != nil {
		return form, err
	}
	needed := rule.Present
	if !alone {
		needed = rule.Required.Message(h.Texts.In(lang.Locale(r)).Get("composer.empty"))
	}
	err = r.ValidateInto(&form,
		rule.Field(&form.Body, needed, api.Text, lengthFrom(comment.Body)),
		rule.Field(&form.Format, rule.Required, rule.In(models.Formats...)),
		rule.Field(&form.EditedAt, rule.Present),
	)

	return form, err
}

// lengthFrom lets a text that is longer than the limit already stay as long as it is.
func lengthFrom(stored string) validation.Rule {
	return rule.Max(max(maxTextLength, utf8.RuneCountInString(stored)))
}

func seen(editedAt *string) string {
	if editedAt == nil {
		return ""
	}

	return *editedAt
}

// edited shows the text as it is now, after a refused edit too.
func edited[T any](h Edits, r *web.Request, err error, id int64, find func(ctx context.Context, id int64) (*T, error)) *web.Response {
	refusal := h.refusalOf(r, err)
	if err != nil && refusal == nil {
		return web.Fail(err)
	}
	document, err := find(r, id)
	if err == nil && refusal != nil {
		refusal.Data = document

		return web.Fail(refusal)
	}

	return answerOf(document, err)
}

func (h Edits) refusalOf(r *web.Request, err error) *api.Refusal {
	words := h.Texts.In(lang.Locale(r))
	switch {
	case errors.Is(err, reports.ErrTakesNoEdits):
		return &api.Refusal{Code: "closed", Message: words.Get("edit.closed")}
	case errors.Is(err, reports.ErrTextChanged):
		return &api.Refusal{Code: "changed", Message: words.Get("edit.changed")}
	default:
		return nil
	}
}
