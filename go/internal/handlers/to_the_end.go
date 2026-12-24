package handlers

import (
	"context"
	"net/http"
	"time"

	"go.laravel.com/web"
)

// ToTheEnd finishes a change when the browser goes away in the middle. It would else be saved without its file, or
// without anybody hearing of it. The timeout is that of the route, which ends work that waits for a row or a disk.
func ToTheEnd(timeout time.Duration) web.MiddlewareFunc {
	return func(r *web.Request, next web.Next) *web.Response {
		if r.Method == http.MethodGet || r.Method == http.MethodHead {
			return next(r)
		}
		ctx, cancel := context.WithTimeout(context.WithoutCancel(r.Context()), timeout)
		defer cancel()

		return next(r.WithContext(ctx))
	}
}
