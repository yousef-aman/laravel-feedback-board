package files

import (
	"regexp"

	"go.laravel.com/validation/rule"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

const inlineKey = `[a-z0-9]{8,32}`

// InlineKey is the rule for the key that comes with an image, whose text shows it as ![name](image:key).
var InlineKey = rule.Regex(`^` + inlineKey + `$`)

var mention = regexp.MustCompile(`image:(` + inlineKey + `)`)

// Mentions gives every key in a text, wherever it stands, so that a doubtful one still keeps its image.
func Mentions(text string) []string {
	keys := []string{}
	for _, found := range mention.FindAllStringSubmatch(text, -1) {
		keys = append(keys, found[1])
	}

	return keys
}

// ShowInline gives an image its key. No other file takes one.
func ShowInline(file *models.Attachment, key string) {
	if key != "" && IsImage(*file) {
		file.InlineKey = &key
	}
}
