// Package agents knows the coding agents of the developers: their keys, and what each may do.
package agents

import (
	"net/http"
	"time"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

// Settings is what a [Server] needs from the board.
type Settings struct {
	Replies reports.PreparedReplies
	// Timeout is how long a tool may take.
	Timeout       time.Duration
	ReplyMaxChars int
	// AcceptsImages is for an app whose settings allow a type of image.
	AcceptsImages bool
	MaxImages     int
	MaxImageKB    int
}

// Server answers the requests of agents, after [Authenticate].
type Server func(settings Settings) http.Handler
