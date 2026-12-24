package handlers

import (
	"errors"
	"net/http"

	"go.laravel.com/cache"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

// AfterImages takes the image of a prepared reply from an agent, whose one-time token is its only right here.
type AfterImages struct {
	Replies reports.PreparedReplies
	Files   files.Storage
	Texts   *texts.Catalog
}

// Store answers with an empty 404 whenever the token is no good, so that nobody learns which replies there are.
func (h AfterImages) Store(r *web.Request) *web.Response {
	reply, err := model.FromRoute[models.PreparedReply](r, "reply")
	if err != nil && !db.IsNotFound(err) {
		return web.Fail(err)
	}
	token := r.URL.Query().Get("token")
	if err != nil || !reports.AwaitsImage(r, reply, token) {
		return empty(http.StatusNotFound)
	}

	var form struct {
		Image *web.Upload `json:"image"`
	}
	rules := append([]validation.Rule{rule.Required}, h.Files.Policy.Images().Rules()...)
	err = r.ValidateInto(&form, rule.Field(&form.Image, rules...))
	if invalid, ok := errors.AsType[*web.InputError](err); ok {
		return refuseImage(invalid.Fields[0].Messages...)
	}
	if err != nil {
		return web.Fail(err)
	}
	if form.Image.Extension() == "" {
		return refuseImage(h.Texts.In(lang.Locale(r)).Get("outcomes.image_type_unknown"))
	}

	err = h.Replies.AddImage(r, reply, token, form.Image, h.Files)
	if errors.Is(err, reports.ErrNoImageExpected) {
		return empty(http.StatusNotFound)
	}
	if _, busy := errors.AsType[*cache.LockTimeoutError](err); busy {
		return empty(http.StatusServiceUnavailable)
	}
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(map[string]bool{"stored": true})
}

func refuseImage(messages ...string) *web.Response {
	return web.JSON(map[string][]string{"errors": messages}).WithStatus(http.StatusUnprocessableEntity)
}

func empty(status int) *web.Response {
	return web.NoContent().WithStatus(status)
}
