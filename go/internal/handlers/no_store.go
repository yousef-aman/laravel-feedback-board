// Package handlers answers the board's requests.
package handlers

import "go.laravel.com/web"

// NoStore keeps the Back button from showing someone's reports after they signed out.
func NoStore(r *web.Request, next web.Next) *web.Response {
	return next(r).WithHeader("Cache-Control", "no-store, private")
}

// NoStoreUnder does it for each request to the path, those included that the framework itself refuses.
type NoStoreUnder struct {
	Path string
}

func (n NoStoreUnder) Handle(r *web.Request, next web.Next) *web.Response {
	if !r.Is(n.Path + "/*") {
		return next(r)
	}

	return NoStore(r, next)
}
