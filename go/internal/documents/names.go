package documents

import (
	"context"
	"slices"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
)

// names are the people whom a document mentions, looked up together.
type names map[models.UserRef]people.Person

func namesOf(ctx context.Context, directory people.Directory, mentioned []models.UserRef) (names, error) {
	var refs []models.UserRef
	for _, ref := range mentioned {
		if ref.ID != "" && !slices.Contains(refs, ref) {
			refs = append(refs, ref)
		}
	}

	return directory.Find(ctx, refs)
}

// of is nil for nobody. Someone whose account is gone still has a number.
func (n names) of(ref models.UserRef) *string {
	if ref.ID == "" {
		return nil
	}

	return new(n.label(ref))
}

func (n names) label(ref models.UserRef) string {
	person := n[ref]
	person.Ref = ref

	return person.Label()
}

// reporterLabel is what the report itself says, as reports outlive the accounts of their reporters.
func reporterLabel(name, email *string) *string {
	for _, label := range []*string{name, email} {
		if label != nil && filled(*label) != nil {
			return label
		}
	}

	return nil
}
