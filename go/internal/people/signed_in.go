package people

import (
	"context"

	"go.laravel.com/auth"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/pin"
)

type contextKey struct{}

// SignedIn keeps a page that was left open from acting as whoever signed in since.
type SignedIn struct {
	People Directory
}

func (s SignedIn) Handle(r *web.Request, next web.Next) *web.Response {
	if err := auth.Authenticated(r); err != nil {
		return web.Fail(err)
	}
	person := s.People.Current(r)
	if person == nil {
		return web.Fail(auth.ErrUnauthenticated)
	}
	allowed, err := pin.Allows(r, string(person.Ref.ID))
	if err != nil {
		return web.Fail(err)
	}
	if !allowed {
		return web.Fail(auth.ErrUnauthenticated)
	}

	return next(r.WithContext(With(r.Context(), *person)))
}

func With(ctx context.Context, person Person) context.Context {
	return context.WithValue(ctx, contextKey{}, person)
}

func From(ctx context.Context) Person {
	person, ok := ctx.Value(contextKey{}).(Person)
	if !ok {
		panic("people: this route has no people.SignedIn middleware")
	}

	return person
}
