package handlers

import (
	"context"
	"net/http"

	"go.laravel.com/web"
)

// ToTheEnd finishes a change when the browser goes away in the middle. It would else be saved without its file, or
// without anybody hearing of it.
func ToTheEnd(r *web.Request, next web.Next) *web.Response {
	if r.Method == http.MethodGet || r.Method == http.MethodHead {
		return next(r)
	}

	return next(r.WithContext(context.WithoutCancel(r.Context())))
}
