package pin

import (
	"context"

	"go.laravel.com/lang"
	"go.laravel.com/web"
)

type Middleware struct{}

func (Middleware) Handle(r *web.Request, next web.Next) *web.Response {
	page, err := verify(r, r.URL.Query())
	if err != nil {
		return web.Fail(err)
	}
	if page == nil {
		return next(r)
	}
	ctx := context.WithValue(r.Context(), contextKey{}, page)

	return next(r.WithContext(lang.WithLocale(ctx, page.locale)))
}
