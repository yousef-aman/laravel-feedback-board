// Package launcher prints the report button in the app's pages.
package launcher

import (
	"context"
	"fmt"
	"html/template"
	"strings"

	"go.laravel.com/lang"
	"go.laravel.com/vite"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/screens"
)

var markup = template.Must(template.New("launcher").Parse(
	`<feedback-board-button class="fb-scope" data-form="{{ .FormScript }}" data-config="{{ .ConfigURL }}">
{{- with .Form }}
    <script type="application/json">{{ . }}</script>
{{- end }}
</feedback-board-button>
{{- if .First }}
<script type="module" src="{{ .Script }}"{{ with .Nonce }} nonce="{{ . }}"{{ end }}></script>
{{- end }}
`))

type Launcher struct {
	People    people.Directory
	Documents *screens.Documents
	// Inertia is true for an app that prints its layout once, and so before the visitor signs in.
	Inertia func() bool
}

// ForPage prints the script once, however many buttons the page has.
func (l *Launcher) ForPage(ctx context.Context) func() (template.HTML, error) {
	first := true

	return func() (template.HTML, error) {
		form, err := l.Documents.Form(ctx, l.People.Current(ctx))
		if err != nil {
			return "", fmt.Errorf("launcher: %w", err)
		}
		if form == nil && !l.Inertia() {
			return "", nil
		}
		config, err := links.API(ctx, "config", "lang", lang.Locale(ctx))
		if err != nil {
			return "", fmt.Errorf("launcher: %w", err)
		}

		var html strings.Builder
		err = markup.Execute(&html, map[string]any{
			"Form":       form,
			"FormScript": links.Asset(ctx, "form.js"),
			"ConfigURL":  config,
			"Script":     links.Asset(ctx, "button.js"),
			"Nonce":      vite.CSPNonce(ctx),
			"First":      first,
		})
		first = false

		return template.HTML(html.String()), err
	}
}
