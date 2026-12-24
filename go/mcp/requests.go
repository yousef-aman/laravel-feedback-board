package mcp

import (
	"net/http"
	"net/url"
	"strings"

	laravel "go.laravel.com"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
)

const refusedOrigin = `{"jsonrpc":"2.0","error":{"code":-32600,"message":"Forbidden: The request origin is not allowed."}}`

// forAgents keeps the pages of other sites out, and takes a request whatever it says about the types it accepts.
func forAgents(server http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if !allowsOrigin(r) {
			w.Header().Set("Content-Type", "application/json")
			w.WriteHeader(http.StatusForbidden)
			_, _ = w.Write([]byte(refusedOrigin))

			return
		}
		r = r.Clone(r.Context())
		r.Header.Set("Accept", "application/json, text/event-stream")
		r.Header.Set("Content-Type", "application/json")
		server.ServeHTTP(w, r)
	})
}

// allowsOrigin holds for an agent, which names no origin, and for the pages of this app and of the developer's computer.
func allowsOrigin(r *http.Request) bool {
	header := r.Header.Get("Origin")
	if header == "" {
		return true
	}
	origin, err := url.Parse(strings.ToLower(header))
	if err != nil {
		return false
	}
	switch origin.Hostname() {
	case "localhost", "127.0.0.1", "::1":
		return true
	}

	address, err := links.Agents(r.Context())
	if err != nil {
		laravel.Report(r.Context(), err)

		return false
	}

	return strings.HasPrefix(strings.ToLower(address), origin.Scheme+"://"+origin.Host+"/")
}
