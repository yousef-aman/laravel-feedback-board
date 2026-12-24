package feedbackboard

import (
	"net/http"
	"strconv"

	"go.laravel.com/middleware"
	"go.laravel.com/rate"
	"go.laravel.com/routing"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/agents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/handlers"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

const afterImagesPerMinute = 10

// agentRoutes have no session.
type agentRoutes struct {
	prefix            string
	requestsPerMinute int

	authenticate agents.Authenticate
	server       http.Handler
	afterImages  handlers.AfterImages
}

func newAgentRoutes(cfg Config, users people.Directory, catalog *texts.Catalog, storage files.Storage) agentRoutes {
	replies := reports.PreparedReplies{Enabled: cfg.MCP.outcomesOn(), People: users}

	return agentRoutes{
		prefix:            cfg.RoutePrefix,
		requestsPerMinute: cfg.MCP.RequestsPerMinute,
		authenticate:      agents.Authenticate{People: users, Highest: cfg.MCP.highestLevel()},
		server: cfg.MCP.Server(agents.Settings{
			Replies:       replies,
			ReplyMaxChars: cfg.MCP.ReplyMaxChars,
			AcceptsImages: len(storage.Policy.Images().Extensions) > 0,
			MaxImages:     cfg.MCP.MaxImages,
			MaxImageKB:    cfg.MCP.MaxImageKB,
		}),
		afterImages: handlers.AfterImages{Replies: replies, Files: storage, Texts: catalog},
	}
}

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
