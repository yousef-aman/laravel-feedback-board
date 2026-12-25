package texts_test

import (
	"io/fs"
	"os"
	"strings"
	"sync"
	"testing"
	"testing/fstest"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

var own = os.DirFS("../../lang")

func file(json string) *fstest.MapFile {
	return &fstest.MapFile{Data: []byte(json)}
}

func catalog(t *testing.T, host fs.FS, fallback string) *texts.Catalog {
	t.Helper()
	catalog, err := texts.NewCatalog(own, host, fallback)
	if err != nil {
		t.Fatal(err)
	}

	return catalog
}

func TestEveryLanguageHasEveryText(t *testing.T) {
	all := catalog(t, nil, "en")
	files, err := fs.Glob(own, "*.json")
	if err != nil || len(files) < 60 {
		t.Fatalf("found %d languages: %v", len(files), err)
	}

	for _, name := range files {
		// Only the language itself: a missing text would otherwise read as English.
		language := all.In(strings.TrimSuffix(name, ".json"))[:1]
		for _, text := range all.Names("dir", "form", "board", "reports", "item", "type", "status", "agents") {
			if language.Get(text) == text {
				t.Errorf("%s has no %s", name, text)
			}
		}
	}
}

func TestTextsComeFromTheClosestLanguage(t *testing.T) {
	host := fstest.MapFS{
		"ar_SA.json": file(`{"close":"من السعودية"}`),
		"ar.json":    file(`{"close":"من العربية","form":{"submit":"أرسل"}}`),
		"fr.json":    file(`{"launcher":"Dites-nous"}`),
		"eo.json":    file(`{"reports":{"subheading":"Skribu al ni"},"close":""}`),
	}
	all := catalog(t, host, "fr")

	for _, test := range []struct{ rule, locale, name, want string }{
		{"the app's own text of the region", "ar-SA", "close", "من السعودية"},
		{"the app's own text of the language", "ar_SA", "form.submit", "أرسل"},
		{"the package's text of the language", "ar_SA", "form.cancel", "إلغاء"},
		{"a language that only the app has", "eo", "reports.subheading", "Skribu al ni"},
		{"an empty text counts as missing", "eo", "close", "Fermer"},
		{"the app's own text of the fallback", "eo", "launcher", "Dites-nous"},
		{"a language nobody has", "xx", "form.cancel", "Annuler"},
	} {
		if got := all.In(test.locale).Get(test.name); got != test.want {
			t.Errorf("%s: got %q, want %q", test.rule, got, test.want)
		}
	}

	if got := catalog(t, nil, "xx").In("yy").Get("form.cancel"); got != "Cancel" {
		t.Errorf("with an unknown fallback: got %q, want the English text", got)
	}
}

func TestPlaceholders(t *testing.T) {
	english := catalog(t, nil, "en").In("en")

	if got, want := english.Get("form.attachments_hint", "types", ":size", "size", "10"), "Allowed: :size · up to 10 MB each"; got != want {
		t.Errorf("got %q, want %q", got, want)
	}
	if got, want := english.Get("form.max_files_reached"), "You can attach up to :count files."; got != want {
		t.Errorf("got %q, want %q", got, want)
	}
}

func TestTreeNestsTheNames(t *testing.T) {
	all := catalog(t, nil, "en")
	tree := all.In("en").Tree(all.Names("close", "files", "form.cancel"))

	form, _ := tree["form"].(map[string]any)
	files, _ := tree["files"].(map[string]any)
	if len(tree) != 3 || tree["close"] != "Close" || len(form) != 1 || form["cancel"] != "Cancel" || files["mb"] != ":size MB" {
		t.Errorf("got %v", tree)
	}
}

func TestTheAppsFilesAreChecked(t *testing.T) {
	for rule, host := range map[string]fstest.MapFS{
		"no files":           {},
		"broken JSON":        {"en.json": file(`{"close":`)},
		"a number as a text": {"en.json": file(`{"form":{"submit":5}}`)},
		"one language twice": {"pt_BR.json": file(`{}`), "pt-br.json": file(`{}`)},
	} {
		if _, err := texts.NewCatalog(own, host, "en"); err == nil {
			t.Errorf("%s: no error", rule)
		}
	}
}

func TestManyRequestsMayReadALanguageAtOnce(t *testing.T) {
	all := catalog(t, nil, "en")

	var group sync.WaitGroup
	for range 16 {
		group.Go(func() {
			if got := all.In("ar").Get("form.cancel"); got != "إلغاء" {
				t.Errorf("got %q", got)
			}
		})
	}
	group.Wait()
}
