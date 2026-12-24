package feedbackboard

import (
	"go.laravel.com/routing"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/documents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/handlers"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/once"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

func newBoard(cfg Config, users people.Directory, storage files.Storage, catalog *texts.Catalog) handlers.Board {
	return handlers.Board{
		Documents: documents.ForDevelopers{
			Replies: reports.PreparedReplies{Enabled: cfg.MCP.outcomesOn(), People: users},
		},
		Files:         storage,
		Once:          once.Guard{Texts: catalog},
		ReplyMaxChars: cfg.MCP.ReplyMaxChars,
		Texts:         catalog,
	}
}

// registerBoard adds the part of the API that is for developers alone.
func (b routes) registerBoard(api, withFile *routing.Router) {
	developersOnly := web.MiddlewareFunc(handlers.DevelopersOnly)

	board := api.Middleware(developersOnly).Prefix("/board").Name("board.")
	board.Get("/", b.board.Show).Name("show")
	board.Post("/moves", b.board.Move).Name("moves.store")
	board.Get("/reports/{report}", b.board.Report).Name("reports.show")
	board.Post("/reports/{report}/status", b.board.Status).Name("reports.status")
	board.Post("/reports/{report}/priority", b.board.Priority).Name("reports.priority")
	board.Post("/reports/{report}/assignee", b.board.Assignee).Name("reports.assignee")
	board.Post("/reports/{report}/prepared/send", b.board.SendPrepared).Name("reports.prepared.send")
	board.Post("/reports/{report}/prepared/approve", b.board.ApprovePrepared).Name("reports.prepared.approve")
	board.Post("/reports/{report}/prepared/edit", b.board.EditPrepared).Name("reports.prepared.edit")
	board.Post("/reports/{report}/prepared/discard", b.board.DiscardPrepared).Name("reports.prepared.discard")

	withFile.Middleware(developersOnly).Post("/board/reports/{report}/comments", b.board.Comment).
		Name("board.reports.comments.store")
}
