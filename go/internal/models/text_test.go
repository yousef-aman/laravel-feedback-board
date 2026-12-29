package models_test

import (
	"testing"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

func TestTheFormatOfAComment(t *testing.T) {
	for name, test := range map[string]struct {
		comment models.Comment
		want    models.Format
	}{
		"of a person":                {models.Comment{AuthorRole: models.RoleDeveloper}, models.FormatPlain},
		"of a person who formats":    {models.Comment{AuthorRole: models.RoleReporter, BodyFormat: new(models.FormatMarkdown)}, models.FormatMarkdown},
		"of an agent":                {models.Comment{AuthorRole: models.RoleAI}, models.FormatMarkdown},
		"of an agent who says plain": {models.Comment{AuthorRole: models.RoleAI, BodyFormat: new(models.FormatPlain)}, models.FormatPlain},
	} {
		if got := test.comment.Format(); got != test.want {
			t.Errorf("a comment %s is %s, want %s", name, got, test.want)
		}
	}
}

func TestTheWordsOfAText(t *testing.T) {
	const text = "1. Open **Orders**\n2. Press ![save.png](image:save12345)"

	if got := models.FormatPlain.Plain(text); got != text {
		t.Errorf("a plain text became %q", got)
	}
	if got, want := models.FormatMarkdown.Plain(text), "1. Open Orders\n2. Press save.png"; got != want {
		t.Errorf("a formatted text became %q, want %q", got, want)
	}
}

// The key is the same in every edition of the board, as they share their tables.
func TestTheKeyOfAMember(t *testing.T) {
	const want = "613365a056e0c1a227c948b35ec746a13ff36cb6559fd8080acf0aca17805b8c"
	if got := (models.UserRef{Type: "user", ID: "12"}).Key(); got != want {
		t.Errorf("the key is %s, want %s", got, want)
	}
}
