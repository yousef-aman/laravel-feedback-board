package handlers

import (
	"mime"
	"net/http"
	"strings"

	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

// preparedAct says which reply was on the screen.
type preparedAct struct {
	Fingerprint string `json:"fingerprint"`
	// Body is for an edit alone.
	Body string `json:"body"`
}

func (f *preparedAct) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Fingerprint, rule.Required),
		rule.Field(&f.Body, api.Text),
	)
}

func (h Board) SendPrepared(r *web.Request) *web.Response {
	return h.act(r, func(reply models.PreparedReply, form preparedAct) error {
		return h.Documents.Replies.Send(r, reply, form.Fingerprint, people.From(r).Ref, models.ViaBoard)
	})
}

func (h Board) ApprovePrepared(r *web.Request) *web.Response {
	return h.act(r, func(reply models.PreparedReply, form preparedAct) error {
		return h.Documents.Replies.Approve(r, reply, form.Fingerprint, people.From(r).Ref, models.ViaBoard)
	})
}

func (h Board) EditPrepared(r *web.Request) *web.Response {
	return h.act(r, func(reply models.PreparedReply, form preparedAct) error {
		if err := r.ValidateInto(&form, rule.Field(&form.Body, rule.Required, rule.Max(h.ReplyMaxChars))); err != nil {
			return err
		}

		return h.Documents.Replies.Edit(r, reply, form.Fingerprint, form.Body, people.From(r).Ref)
	})
}

func (h Board) DiscardPrepared(r *web.Request) *web.Response {
	return h.act(r, func(reply models.PreparedReply, form preparedAct) error {
		return h.Documents.Replies.Discard(r, reply, form.Fingerprint)
	})
}

func (h Board) act(r *web.Request, do func(reply models.PreparedReply, form preparedAct) error) *web.Response {
	report, form, err := changeOf[preparedAct](r)
	if err != nil {
		return web.Fail(err)
	}
	reply, err := h.Documents.Replies.Waiting(r, report)
	if err != nil {
		return web.Fail(err)
	}
	if reply == nil {
		return h.changed(r, report.ID, reports.ProblemNotWaiting)
	}

	return h.changed(r, report.ID, do(*reply, form))
}

func codeOf(problem reports.Problem) string {
	switch problem {
	case reports.ProblemChanged:
		return "changed"
	case reports.ProblemApproverGone:
		return "approver_gone"
	default:
		return "gone"
	}
}

// PreparedImage is what a developer sees before a reply is sent. After that it is a file of the comment.
func (h Board) PreparedImage(r *web.Request) *web.Response {
	if !h.Documents.Replies.Enabled {
		return web.Abort(http.StatusNotFound)
	}
	reply, err := model.FromRoute[models.PreparedReply](r)
	if err != nil {
		return web.Fail(err)
	}
	image := reply.Image()
	if image == nil || !files.IsImage(*image) {
		return web.Abort(http.StatusNotFound)
	}

	disk, err := diskOf(r, image.Disk)
	if err != nil {
		return web.Fail(err)
	}

	return web.DiskFile(disk, image.Path).
		WithHeader("Content-Type", strings.ToLower(*image.MIME)).
		WithHeader("Content-Disposition", mime.FormatMediaType("inline", map[string]string{"filename": image.OriginalName})).
		Then(imageHeaders).
		Then(func(_ *web.Request, res *web.Response) error {
			res.Header.Set("Cache-Control", "private, no-store")

			return nil
		})
}
