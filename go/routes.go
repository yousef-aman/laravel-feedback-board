package feedbackboard

import (
	"net/http"
	"strconv"
	"time"

	"go.laravel.com/middleware"
	"go.laravel.com/rate"
	"go.laravel.com/routing"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/agents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/handlers"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/pin"
)

const (
	filesPerMinute       = 60
	afterImagesPerMinute = 10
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

	api := board.Prefix("/api/v1").Name("api.v1.").Middleware(noStore, pin.Middleware{}, signedIn).JSON()
	api.Get("/config", b.pages.Config).Name("config")
	api.Post("/reports", b.reports.Store).Name("reports.store").
		Middleware(perMinute("reports", b.reportsPerMinute))
	api.Get("/reports", b.myReports.Index).Name("reports.index")
	api.Get("/reports/{report}", b.myReports.Show).Name("reports.show")

	withFile := api.Limits(web.Limits{Uploads: b.attachments.Files.Policy.BodyLimit()}).Timeout(uploadTimeout)
	withFile.Post("/reports/{report}/attachments", b.attachments.Store).Name("reports.attachments.store").
		Middleware(perMinute("files", filesPerMinute))
	withFile.Post("/comments/{comment}/attachments", b.attachments.StoreForComment).Name("comments.attachments.store").
		Middleware(perMinute("files", filesPerMinute))

	api.Get("/agent-keys", b.agentKeys.Index).Name("agent-keys.index")
	api.Post("/agent-keys", b.agentKeys.Store).Name("agent-keys.store")
	api.Post("/agent-keys/{id}/revoke", b.agentKeys.Revoke).Name("agent-keys.revoke").Where("id", routing.Number)
}

type agentRoutes struct {
	prefix            string
	requestsPerMinute int

	authenticate agents.Authenticate
	server       http.Handler
	afterImages  handlers.AfterImages
}

// register is for routes without a session.
func (a agentRoutes) register(route *routing.Router) {
	board := route.Prefix(a.prefix).Name(links.Name + ".")

	board.Middleware(a.authenticate, perKey("mcp", a.requestsPerMinute)).JSON().
		Handle("/mcp", a.server).Name("mcp")
	if a.afterImages.Replies.Enabled {
		board.Post("/mcp/fix-image/{reply}", a.afterImages.Store).Name("mcp.fix-image").Where("reply", routing.Number).
			Middleware(perMinute("after-images", afterImagesPerMinute)).
			Limits(web.Limits{Uploads: a.afterImages.Files.Policy.BodyLimit()}).Timeout(uploadTimeout)
	}
}

// perKey gives an agent's key one count for all the routes of a bucket.
func perKey(bucket string, requests int) web.Middleware {
	throttle := middleware.Throttle{Limit: rate.PerMinute(requests), Bucket: links.Name + "." + bucket}

	return web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		return throttle.WithKey(strconv.FormatInt(agents.From(r).Key.ID, 10)).Handle(r, next)
	})
}

// perMinute gives a user one count for all the routes of a bucket.
func perMinute(bucket string, requests int) web.Middleware {
	return middleware.Throttle{Limit: rate.PerMinute(requests), Bucket: links.Name + "." + bucket}
}
