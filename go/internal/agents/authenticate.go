package agents

import (
	"context"

	"go.laravel.com/auth"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
)

// Agent is the coding agent of a developer.
type Agent struct {
	Key models.AgentKey
	// Level is what the key allows in this app.
	Level models.Level
}

// Authenticate lets a request act for the developer who owns its key. The developer is asked for each time, so that
// a key stops at once when it is revoked, or when its owner may no longer manage the board.
type Authenticate struct {
	People people.Directory
	// Highest is the most that any key allows.
	Highest models.Level
}

func (a Authenticate) Handle(r *web.Request, next web.Next) *web.Response {
	ctx, err := a.signIn(r)
	if err != nil {
		r.Report(err)

		return web.Fail(auth.ErrUnauthenticated).WithHeader("WWW-Authenticate", `Bearer realm="mcp", error="invalid_token"`)
	}

	return next(r.WithContext(ctx))
}

func (a Authenticate) signIn(r *web.Request) (context.Context, error) {
	key, err := findKey(r, r.BearerToken())
	if err != nil {
		return nil, err
	}
	ctx, err := a.People.SignIn(r.Context(), key.Owner)
	if err != nil {
		return nil, err
	}
	owner := a.People.Current(ctx)
	if owner == nil || !owner.Developer {
		return nil, auth.ErrUnauthenticated
	}
	if err := touch(ctx, &key); err != nil {
		return nil, err
	}

	return With(people.With(ctx, *owner), Agent{Key: key, Level: key.Level.AtMost(a.Highest)}), nil
}

type contextKey struct{}

func With(ctx context.Context, agent Agent) context.Context {
	return context.WithValue(ctx, contextKey{}, agent)
}

func From(ctx context.Context) Agent {
	agent, ok := ctx.Value(contextKey{}).(Agent)
	if !ok {
		panic("agents: this route has no agents.Authenticate middleware")
	}

	return agent
}
