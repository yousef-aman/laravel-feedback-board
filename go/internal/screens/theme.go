package screens

import "context"

type themeKey struct{}

func WithTheme(ctx context.Context, theme string) context.Context {
	return context.WithValue(ctx, themeKey{}, theme)
}

func (d *Documents) theme(ctx context.Context) string {
	if theme, ok := ctx.Value(themeKey{}).(string); ok {
		return theme
	}

	return d.settings.Theme
}
