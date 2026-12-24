package feedbackboard

import (
	"context"

	laravel "go.laravel.com"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/screens"
)

// Screen is what a page of the app needs to show a screen of the board:
//
//	{{ if .Reports.Config }}
//	<feedback-board-reports class="fb-scope">
//		<script type="application/json">{{ .Reports.Config }}</script>
//	</feedback-board-reports>
//	<script type="module" src="{{ .Reports.Script }}"></script>
//	{{ end }}
//
// The element for [BoardScreen] is feedback-board-kanban.
type Screen struct {
	// Script is the address of the script that draws the screen.
	Script string `json:"script"`
	// Config is what the screen starts from. It is nil for a guest, and for a
	// user who may not open the screen.
	Config any `json:"config"`
}

// ReportsScreen returns "My reports" for the signed-in user.
func ReportsScreen(ctx context.Context) (Screen, error) {
	board := boardOf(ctx)

	return screenOf(ctx, board.people, board.documents.Reports)
}

// BoardScreen returns the board, which only developers may open.
func BoardScreen(ctx context.Context) (Screen, error) {
	board := boardOf(ctx)

	return screenOf(ctx, board.people, board.documents.Board)
}

// Button returns what the report button starts from, or nil for someone who
// gets no button. An Inertia app shares it, as it prints its layout only once:
//
//	"feedbackBoard": inertia.Lazy(feedbackboard.Button),
func Button(ctx context.Context) (any, error) {
	board := boardOf(ctx)
	form, err := board.documents.Form(ctx, board.people.Current(ctx))
	if err != nil || form == nil {
		return nil, err
	}

	return form, nil
}

// installed is the board of an app, as the functions of the package find it.
type installed struct {
	userType  string
	people    people.Directory
	documents *screens.Documents
}

func boardOf(ctx context.Context) *installed {
	return laravel.ServicesOf[*installed](ctx)
}

func screenOf[T any](ctx context.Context, directory people.Directory, configFor func(ctx context.Context, person people.Person) (*T, error)) (Screen, error) {
	screen := Screen{Script: links.Asset(ctx, "screens.js")}
	person := directory.Current(ctx)
	if person == nil {
		return screen, nil
	}
	config, err := configFor(ctx, *person)
	if err != nil {
		return Screen{}, err
	}
	if config != nil {
		screen.Config = config
	}

	return screen, nil
}
