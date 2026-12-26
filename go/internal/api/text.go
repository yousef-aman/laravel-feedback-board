package api

import (
	"context"
	"strings"
	"unicode/utf8"

	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

// Text accepts what every database can keep as text. A form may send any bytes.
var Text = rule.Func(func(_ context.Context, field validation.Field) error {
	text := field.String()
	if !utf8.ValidString(text) || strings.ContainsRune(text, 0) {
		return &validation.Failure{Rule: "regex"}
	}

	return nil
})

// Clean is for text that nobody can correct, such as a header.
func Clean(text string) string {
	return strings.ReplaceAll(strings.ToValidUTF8(text, "?"), "\x00", "")
}
