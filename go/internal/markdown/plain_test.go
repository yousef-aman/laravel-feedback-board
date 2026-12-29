package markdown_test

import (
	"encoding/json/v2"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/markdown"
)

func TestAFormattedTextReadsAsAPlainOne(t *testing.T) {
	recorded, err := os.ReadFile("../../../tests/contract/plain-text.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases []struct{ Markdown, Text string }
	if err := json.Unmarshal(recorded, &cases); err != nil {
		t.Fatal(err)
	}
	if len(cases) == 0 {
		t.Fatal("nothing is recorded")
	}

	for _, test := range cases {
		if text := markdown.PlainText(test.Markdown); text != test.Text {
			t.Errorf("%q reads %q, want %q", test.Markdown, text, test.Text)
		}
	}
}

func TestEveryPartOfMarkdownHasAPlainForm(t *testing.T) {
	for text, want := range map[string]string{
		"Title\n=====\n\nSecond\n---\n\nText":                                    "Title\n\nSecond\n\nText",
		"a | b\n--|--\n`x` | *y*\n | z":                                          "a | b\nx | y\nz",
		"- [ ] open\n- [X] done":                                                 "- [ ] open\n- [x] done",
		"> - quoted\n>   list\nand on":                                           "- quoted\n  list\n  and on",
		"<div>\n**not bold**\n</div>\n\nA <b>tag</b> &amp; &copy; &#65;":         "<div>\n**not bold**\n</div>\n\nA <b>tag</b> & © A",
		"See [the docs][d], [d] and [none].\n\n[d]: https://example.com/a \"T\"": "See the docs (https://example.com/a), d (https://example.com/a) and [none].",
		"https://example.com/a_b_c. and www.example.com, not a_b_":               "https://example.com/a_b_c. and www.example.com, not a_b_",
		"    code *here*\n\n~~~\n1. as it is\n~~~":                               "code *here*\n\n1. as it is",
		"1. one\n\n   two\n\n   ```\n   three\n   ```":                           "1. one\n   two\n   three",
		"****\n\n***\n\ntext":                                                    "text",
		"[![shot](image:abcd1234)](https://example.com)":                         "shot (https://example.com)",
		"[](https://example.com) [x](<a b>) ![y][none]":                          "https://example.com x (a%20b) ![y][none]",
		"~~gone~~ `` ` `` \\\\ 5 * 6 * 7":                                        "gone ` \\ 5 * 6 * 7",
		"* a\n+ b\n\t- c":                                                        "- a\n\n- b\n  - c",
		"- a\r\n- b\r\n\r\nThe **end**":                                          "- a\n- b\n\nThe end",
		"1) one\n2) two":                                                         "1. one\n2. two",
	} {
		if plain := markdown.PlainText(text); plain != want {
			t.Errorf("%q reads %q, want %q", text, plain, want)
		}
	}
}

func TestATextFullOfOpenMarksTakesNoLongTime(t *testing.T) {
	for _, mark := range []string{"*a ", "[", "![", "[a](", "[a](<b", "`a``b", "> ", "- ", "<!--", "<a b=\"", "a@b.c_", "[a]: b\n", "a|b\n-|-\n"} {
		text := strings.Repeat(mark, 16000/len(mark))
		start := time.Now()
		markdown.PlainText(text)
		if took := time.Since(start); took > 2*time.Second {
			t.Errorf("a text of %q took %s", mark, took)
		}
	}
}
