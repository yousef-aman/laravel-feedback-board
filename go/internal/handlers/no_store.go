// Package handlers answers the board's requests.
package handlers

import "go.laravel.com/web"

// NoStore keeps the Back button from showing someone's reports after they signed out.
func NoStore(r *web.Request, next web.Next) *web.Response {
	return next(r).WithHeader("Cache-Control", "no-store, private")
}
