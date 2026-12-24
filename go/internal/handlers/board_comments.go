package handlers

import (
	"net/http"

	"go.laravel.com/model"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/documents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

type commentCreated struct {
	CommentID int64                      `json:"comment_id"`
	Report    *documents.DeveloperReport `json:"report"`
}

func (h Board) Comment(r *web.Request) *web.Response {
	report, err := model.FromRoute[models.Report](r)
	if err != nil {
		return web.Fail(err)
	}
	comment, err := h.Comments.Store(r, report, models.RoleDeveloper)
	if err != nil {
		return web.Fail(err)
	}
	document, err := h.current(r, report.ID)
	if err != nil {
		return web.Fail(err)
	}

	return api.Answer(commentCreated{CommentID: comment.ID, Report: document}).WithStatus(http.StatusCreated)
}
