// Package agents knows the coding agents of the developers: their keys, and what each may do.
package agents

import (
	"net/http"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// Settings is what a [Server] needs from the board.
type Settings struct {
	// Highest is the most that any key allows.
	Highest models.Level
}

// Server answers the requests of agents, after [Authenticate].
type Server func(settings Settings) http.Handler
