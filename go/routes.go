package feedbackboard

import (
	"time"

	"go.laravel.com/middleware"
	"go.laravel.com/rate"
	"go.laravel.com/routing"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/handlers"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/pin"
)

const (
	apiPath = "/api/v1"

	filesPerMinute = 60
	// repliesPerMinute counts the edits and the answers to "Did this fix the problem?", too.
	repliesPerMinute = 20

	requestTimeout = 30 * time.Second
	// uploadTimeout leaves time for a photo on a slow phone.
	uploadTimeout = 5 * time.Minute
)

type routes struct {
	prefix           string
	reportsPerMinute int

	people      people.Directory
	pages       handlers.Pages
	reports     handlers.Reports
	myReports   handlers.MyReports
	attachments handlers.Attachments
	edits       handlers.Edits
	board       handlers.Board
	agentKeys   handlers.AgentKeys
}

func (b routes) register(route *routing.Router) {
	noStore := web.MiddlewareFunc(handlers.NoStore)
	signedIn := people.SignedIn{People: b.people}
	board := route.Prefix(b.prefix).Name(links.Name + ".")

	pages := board.Middleware(noStore, signedIn)
	pages.Get("/feedback", b.pages.Reports).Name("page")
	pages.Get("/feedback/board", b.pages.Board).Name("board.page")

	board.Get("/attachments/{attachment}", b.attachments.Show).Name("attachments.show").Middleware(signedIn)

	api := b.api(board, requestTimeout)
	api.Get("/config", b.pages.Config).Name("config")
	api.Post("/reports", b.reports.Store).Name("reports.store").
		Middleware(perMinute("reports", b.reportsPerMinute))
	api.Get("/reports", b.myReports.Index).Name("reports.index")
	api.Get("/reports/{report}", b.myReports.Show).Name("reports.show")
	api.Post("/reports/{report}/answer", b.myReports.Answer).Name("reports.answer.store").
		Middleware(perMinute("replies", repliesPerMinute))
	api.Post("/reports/{report}/edit", b.edits.Report).Name("reports.edit").
		Middleware(perMinute("replies", repliesPerMinute))
	api.Post("/comments/{comment}/edit", b.edits.Comment).Name("comments.edit").
		Middleware(perMinute("replies", repliesPerMinute))

	withFile := b.api(board, uploadTimeout).Limits(web.Limits{Uploads: b.attachments.Files.Policy.BodyLimit()})
	withFile.Post("/reports/{report}/attachments", b.attachments.Store).Name("reports.attachments.store").
		Middleware(perMinute("files", filesPerMinute))
	withFile.Post("/reports/{report}/replies", b.myReports.Reply).Name("reports.replies.store").
		Middleware(perMinute("replies", repliesPerMinute))
	withFile.Post("/comments/{comment}/attachments", b.attachments.StoreForComment).Name("comments.attachments.store").
		Middleware(perMinute("files", filesPerMinute))

	api.Get("/agent-keys", b.agentKeys.Index).Name("agent-keys.index")
	api.Post("/agent-keys", b.agentKeys.Store).Name("agent-keys.store")
	api.Post("/agent-keys/{id}/revoke", b.agentKeys.Revoke).Name("agent-keys.revoke").Where("id", routing.Number)

	b.registerBoard(api, withFile)
	board.Get("/prepared-replies/{prepared_reply}/image", b.board.PreparedImage).Name("prepared-replies.image").
		Middleware(signedIn, web.MiddlewareFunc(handlers.DevelopersOnly))
}

func (b routes) api(board *routing.Router, timeout time.Duration) *routing.Router {
	return board.Prefix(apiPath).Name("api.v1.").Timeout(timeout).
		Middleware(handlers.ToTheEnd(timeout), pin.Middleware{}, people.SignedIn{People: b.people}).
		// An app that has only panels of Filament takes these two out of its own middleware.
		Middleware(middleware.TrimStrings{}, middleware.ConvertEmptyStrings{}).JSON()
}

// perMinute gives a user one count for all the routes of a bucket.
func perMinute(bucket string, requests int) web.Middleware {
	return middleware.Throttle{Limit: rate.PerMinute(requests), Bucket: links.Name + "." + bucket}
}
