package texts_test

import (
	"os"
	"strings"
	"testing"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

func TestTimeTables(t *testing.T) {
	times, err := texts.NewTimes(os.DirFS("../../time"))
	if err != nil {
		t.Fatal(err)
	}

	for locale, name := range map[string]string{
		"pt_BR": "pt_BR", "pt-BR": "pt_BR", "PT-br": "pt_BR", "sr_CYRL": "sr_Cyrl",
		"ar_SA": "ar", "en-GB": "en", "sr-Cyrl-RS": "sr_Cyrl",
		"sr": "sr_Latn", "sr_RS": "sr_Cyrl", "sr@latin": "sr_Latn", "sr_RS@cyrillic": "sr_Cyrl",
		"zh": "zh_CN", "zh-Hant": "zh_TW", "zh_Hant_TW": "zh_TW", "zh_MO": "zh_HK",
	} {
		want, err := os.ReadFile("../../time/" + name + ".json")
		if err != nil {
			t.Fatal(err)
		}
		if got := times.Table(locale); string(got) != string(want) {
			t.Errorf("%s doesn't read %s.json", locale, name)
		}
	}

	files, err := os.ReadDir("../../time")
	if err != nil {
		t.Fatal(err)
	}
	for _, file := range files {
		if times.Table(strings.TrimSuffix(file.Name(), ".json")) == nil {
			t.Errorf("%s isn't read", file.Name())
		}
	}

	for _, locale := range []string{"xx", "xx_YY", "", "_", ".", "..", "../../composer", "ar.json", "ar\x00", "/etc/passwd"} {
		if got := times.Table(locale); got != nil {
			t.Errorf("%q has a table", locale)
		}
	}
}

func TestTag(t *testing.T) {
	for locale, want := range map[string]string{
		"en": "en", "pt_BR": "pt-BR", "zh_Hant_TW": "zh-Hant-TW",
		"sr@latin": "sr-Latn", "sr_RS@cyrillic": "sr-Cyrl-RS", "ca_ES@euro": "ca-ES",
	} {
		if got := texts.Tag(locale); got != want {
			t.Errorf("Tag(%q) = %q, want %q", locale, got, want)
		}
	}
}
