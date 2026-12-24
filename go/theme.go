package feedbackboard

import (
	"context"
	"slices"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/screens"
)

// WithTheme gives the button and the screens of one request another theme than
// [Config.Theme], such as the one a person chose. Call it in a middleware of
// the web group:
//
//	return next(r.WithContext(feedbackboard.WithTheme(r, theme)))
//
// A theme that doesn't exist changes nothing.
func WithTheme(ctx context.Context, theme string) context.Context {
	if !slices.Contains(themes, theme) {
		return ctx
	}

	return screens.WithTheme(ctx, theme)
}
