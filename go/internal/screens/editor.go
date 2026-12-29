package screens

import (
	"context"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

// Editor is the script that turns a field into one for formatted texts. A screen loads it when somebody writes.
type Editor struct {
	URL     string            `json:"url"`
	Strings map[string]string `json:"strings"`
}

var editorText = map[string]string{
	"label":        "editor.label",
	"bold":         "editor.bold",
	"italic":       "editor.italic",
	"heading":      "editor.heading",
	"numbered":     "editor.numbered",
	"bullets":      "editor.bullets",
	"link":         "editor.link",
	"link_address": "editor.link_address",
	"link_save":    "outcomes.save",
	"link_remove":  "editor.link_remove",
	"image":        "composer.attach_image",
	"remove_image": "composer.remove_image",
}

func editor(ctx context.Context, text texts.Texts) *Editor {
	strings := make(map[string]string, len(editorText))
	for name, key := range editorText {
		strings[name] = text.Get(key)
	}

	return &Editor{URL: links.Asset(ctx, "editor.js"), Strings: strings}
}
