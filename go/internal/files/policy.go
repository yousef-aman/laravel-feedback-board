// Package files takes in the files that people attach, and gives them out again.
package files

import (
	"context"
	"path"
	"slices"
	"strconv"
	"strings"

	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

type Policy struct {
	MaxFiles   int
	MaxKB      int
	Extensions []string
}

func (p Policy) Images() Policy {
	allowed := p.Extensions
	p.Extensions = nil
	for _, image := range images {
		if slices.Contains(allowed, image.extension) {
			p.Extensions = append(p.Extensions, image.extension)
		}
	}

	return p
}

// Rules check an upload by its content, not by its name. They leave it to others whether there must be one.
func (p Policy) Rules() []validation.Rule {
	return []validation.Rule{rule.File, notEmpty, rule.Mimes(p.Extensions...), rule.Max(p.MaxKB)}
}

// notEmpty refuses a file without content, which would pass for a text.
var notEmpty = rule.Func(func(_ context.Context, field validation.Field) error {
	if file, ok := field.File(); ok && file.Size() == 0 {
		return &validation.Failure{Rule: "file"}
	}

	return nil
})

// BodyLimit is never under the framework's 16 MB, so that whoever sends too much reads what the limit is.
func (p Policy) BodyLimit() int64 {
	return max(16<<20, int64(p.MaxKB)<<10+1<<20)
}

// Megabytes writes 10240 KB as 10, and 1536 KB as 1.5.
func (p Policy) Megabytes() string {
	tenths := (p.MaxKB*10 + 512) / 1024
	text := strconv.Itoa(tenths / 10)
	if rest := tenths % 10; rest != 0 {
		text += "." + strconv.Itoa(rest)
	}

	return text
}

// images are the types that the board shows in its pages.
var images = []struct{ extension, mime string }{
	{"jpg", "image/jpeg"},
	{"jpeg", "image/jpeg"},
	{"png", "image/png"},
	{"gif", "image/gif"},
	{"webp", "image/webp"},
	{"jfif", "image/jpeg"},
	{"jpe", "image/jpeg"},
}

// ImageTypes are the contents of the images.
func ImageTypes() []string {
	var types []string
	for _, image := range images {
		if !slices.Contains(types, image.mime) {
			types = append(types, image.mime)
		}
	}

	return types
}

// IsImage wants the content and the name to agree, as a browser may go by either.
func IsImage(file models.Attachment) bool {
	if file.MIME == nil {
		return false
	}
	extension := strings.ToLower(strings.TrimPrefix(path.Ext(file.OriginalName), "."))
	for _, image := range images {
		if image.extension == extension {
			return image.mime == strings.ToLower(*file.MIME)
		}
	}

	return false
}
