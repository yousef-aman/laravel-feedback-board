package files_test

import (
	"slices"
	"testing"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

func TestTheImagesThatATextMentions(t *testing.T) {
	for text, want := range map[string][]string{
		"": {},
		"![a.png](image:abcd12345) and ![b \\] c.png](image:efgh67890)": {"abcd12345", "efgh67890"},
		"`![a.png](image:abcd12345)`":                                   {"abcd12345"},
		"![a](https://example.com/a.png) image:short":                   {},
	} {
		if got := files.Mentions(text); !slices.Equal(got, want) {
			t.Errorf("%q mentions %q, want %q", text, got, want)
		}
	}
}

func TestOnlyAnImageTakesAKey(t *testing.T) {
	image := models.Attachment{OriginalName: "a.webp", MIME: new("image/webp")}
	text := models.Attachment{OriginalName: "a.txt", MIME: new("text/plain")}
	files.ShowInline(&image, "abcd12345")
	files.ShowInline(&text, "abcd12345")
	if image.InlineKey == nil || *image.InlineKey != "abcd12345" || text.InlineKey != nil {
		t.Errorf("the image has the key %v and the text %v", image.InlineKey, text.InlineKey)
	}

	image.InlineKey = nil
	files.ShowInline(&image, "")
	if image.InlineKey != nil {
		t.Errorf("an image without a key got %q", *image.InlineKey)
	}
}
