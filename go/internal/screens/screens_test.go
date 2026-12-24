package screens_test

import (
	"encoding/json/v2"
	"io/fs"
	"slices"
	"testing"
	"testing/fstest"

	"go.laravel.com/laraveltest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

const (
	reportsPage = "/feedback-board/feedback"
	boardPage   = "/feedback-board/feedback/board"
)

type screen struct {
	Locale string
	Dir    string
	App    struct{ Name, URL string }
	API    struct{ URL, Query string }
	Images *struct {
		Extensions []string
	}
	Time    map[string]any
	Agents  *struct{ Levels []string }
	Form    *struct{ Strings map[string]string }
	Strings map[string]any
}

// open reads what a page of the board hands to its screen, for a developer who also reports.
func open(t *testing.T, client *laraveltest.Client, page string) screen {
	t.Helper()
	omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})

	return openAs(t, client.ActingAs(omar), page)
}

func openAs(t *testing.T, client *laraveltest.Client, page string) screen {
	t.Helper()
	var read screen
	document := testapp.Document(t, client.Get(page).AssertOK())
	if err := json.Unmarshal([]byte(document), &read, json.MatchCaseInsensitiveNames(true)); err != nil {
		t.Fatal(err)
	}

	return read
}

func env(name, value string) laraveltest.Option {
	return laraveltest.Env(map[string]string{name: value})
}

func text(t *testing.T, tree map[string]any, group, name string) any {
	t.Helper()
	texts, ok := tree[group].(map[string]any)
	if !ok {
		t.Fatalf("the screen has no texts under %s", group)
	}

	return texts[name]
}

func TestTheLevelsOfANewKey(t *testing.T) {
	t.Parallel()
	if agents := open(t, testapp.New(t), boardPage).Agents; agents != nil {
		t.Errorf("an app without agents offers %v", agents.Levels)
	}

	for outcomes, want := range map[string][]string{
		"off":    {"notes"},
		"drafts": {"notes", "drafts"},
		"send":   {"notes", "drafts", "send"},
	} {
		client := testapp.New(t, env("FEEDBACK_BOARD_MCP", "true"), env("FEEDBACK_BOARD_MCP_OUTCOMES", outcomes))
		if agents := open(t, client, boardPage).Agents; agents == nil || !slices.Equal(agents.Levels, want) {
			t.Errorf("with the outcomes %s: got %v, want %v", outcomes, agents, want)
		}
	}
}

func TestAReplyTakesOnlyImages(t *testing.T) {
	t.Parallel()
	accept := func(extensions ...string) laraveltest.Option {
		return testapp.Configure(func(cfg *feedbackboard.Config) { cfg.Attachments.Extensions = extensions })
	}

	images := open(t, testapp.New(t, accept("pdf", "webp", "jpg", "txt")), boardPage).Images
	if images == nil || !slices.Equal(images.Extensions, []string{"jpg", "webp"}) {
		t.Errorf("got %v, want jpg and webp", images)
	}
	if images := open(t, testapp.New(t, accept("pdf")), boardPage).Images; images != nil {
		t.Errorf("got %v from an app that takes no images", images)
	}
}

func TestAFollowerGetsNoForm(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{CannotReport: true})
	testapp.CreateReport(t, client, lena, models.Report{})

	if form := openAs(t, client.ActingAs(lena), reportsPage).Form; form != nil {
		t.Errorf("got the form %v", form)
	}
}

func TestTheLanguageOfAScreen(t *testing.T) {
	t.Parallel()
	for locale, want := range map[string]struct{ tag, dir, close string }{
		"en":       {"en", "ltr", "Close"},
		"ar_SA":    {"ar-SA", "rtl", "إغلاق"},
		"sr@latin": {"sr-Latn", "ltr", "Zatvori"},
		"zh_CN":    {"zh-CN", "ltr", "关闭"},
	} {
		got := open(t, testapp.New(t, env("APP_LOCALE", locale)), boardPage)
		if got.Locale != want.tag || got.Dir != want.dir || got.Strings["close"] != want.close || got.Time == nil {
			t.Errorf("%s: got %q %q %q, want %+v", locale, got.Locale, got.Dir, got.Strings["close"], want)
		}
	}

	// A language that nobody has: the app's fallback, and the browser's own words for times.
	unknown := open(t, testapp.New(t, env("APP_LOCALE", "xx"), env("APP_FALLBACK_LOCALE", "fr")), boardPage)
	if unknown.Locale != "xx" || unknown.Strings["close"] != "Fermer" || unknown.Time != nil {
		t.Errorf("got %q, %q and the times %v", unknown.Locale, unknown.Strings["close"], unknown.Time)
	}
}

func TestTheTextsOfAScreen(t *testing.T) {
	t.Parallel()
	own := func(json string) fs.FS { return fstest.MapFS{"en.json": {Data: []byte(json)}} }
	client := testapp.New(t, testapp.Configure(func(cfg *feedbackboard.Config) {
		cfg.Attachments.MaxFiles, cfg.Attachments.MaxKB = 3, 1536
		cfg.Texts = own(`{"board":{"my_reports":"Your messages"},"form":{"heading":"Tell us"}}`)
	}))

	read := open(t, client, reportsPage)

	if got := text(t, read.Strings, "board", "my_reports"); got != "Your messages" {
		t.Errorf("the page is called %q, want the app's own text", got)
	}
	// The screen fills the placeholders of its own texts, as it knows the file.
	if got := text(t, read.Strings, "form", "max_files_reached"); got != "You can attach up to :count files." {
		t.Errorf("got %q", got)
	}
	form := read.Form.Strings
	if form["heading"] != "Tell us" || form["max_files_reached"] != "You can attach up to 3 files." || form["file_too_large"] != ":name is larger than 1.5 MB." {
		t.Errorf("the form says %q, %q and %q", form["heading"], form["max_files_reached"], form["file_too_large"])
	}
}
