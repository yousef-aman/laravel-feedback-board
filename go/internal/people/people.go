// Package people knows who is signed in and who wrote what.
package people

import (
	"context"
	"strings"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

type Person struct {
	Ref   models.UserRef
	Name  string
	Email string
	// Locale is empty when the app doesn't know which language the user reads.
	Locale    string
	Developer bool
	MayReport bool
}

// Label is the name on a screen.
func (p Person) Label() string {
	for _, label := range []string{p.Name, p.Email} {
		if label = strings.TrimSpace(label); label != "" {
			return label
		}
	}

	return "#" + string(p.Ref.ID)
}

type Directory interface {
	// Current is nil for a guest, and for someone of another user type of the app.
	Current(ctx context.Context) *Person
	// SignIn makes a user the current one, without a session. Nobody is, if the user is gone.
	SignIn(ctx context.Context, ref models.UserRef) (context.Context, error)
	// Find takes one query for all. Those who are gone are missing from the result.
	Find(ctx context.Context, refs []models.UserRef) (map[models.UserRef]Person, error)
}
