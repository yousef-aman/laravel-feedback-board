package reports_test

import (
	"strings"
	"testing"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func TestALongNameIsCut(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	lena := people.Person{Ref: d.lena.Ref(), Name: strings.Repeat("ص", 300), Email: strings.Repeat("e", 300)}

	report, err := reports.Create(d.Context(), "default", lena, reports.Draft{Type: models.TypeBug, Title: "Save fails"})
	d.must(err)

	stored := d.stored(*report)
	if *stored.ReporterName != strings.Repeat("ص", 255) || *stored.ReporterEmail != strings.Repeat("e", 255) {
		t.Errorf("the report is of %s <%s>", *stored.ReporterName, *stored.ReporterEmail)
	}
}
