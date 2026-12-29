// Package markdown reads formatted texts for the places where nothing draws them.
package markdown

import (
	"strconv"
	"strings"
)

// blanks are what the edges of a text lose.
const blanks = " \t\n\v\r\x00"

// PlainText is the text as people read it in an e-mail or a chat. Steps keep their numbers, a link is followed by its
// address, and an image is its name.
func PlainText(markdown string) string {
	document, addresses := parse(markdown)
	text := plainText{addresses: addresses}

	return strings.Trim(text.of(document), blanks)
}

type plainText struct {
	addresses map[string]string // by the label of a reference
}

func (t plainText) of(b *block) string {
	switch b.kind {
	case document, quote:
		return t.join(b, "\n\n")
	case list:
		return t.items(b)
	case item:
		return t.join(b, "\n")
	case table:
		return t.rows(b)
	case code, rawHTML:
		return strings.TrimRight(strings.Join(b.lines, "\n"), blanks)
	case rule:
		return ""
	default:
		return t.words(b, strings.Join(b.lines, "\n"))
	}
}

func (t plainText) join(parent *block, between string) string {
	parts := make([]string, len(parent.children))
	for i, child := range parent.children {
		parts[i] = t.of(child)
	}

	return joinFilled(parts, between)
}

func joinFilled(parts []string, between string) string {
	var filled []string
	for _, part := range parts {
		if part != "" {
			filled = append(filled, part)
		}
	}

	return strings.Join(filled, between)
}

func (t plainText) items(list *block) string {
	lines := make([]string, len(list.children))
	for i, item := range list.children {
		mark := "- "
		if list.ordered {
			mark = strconv.Itoa(list.start+i) + ". "
		}
		lines[i] = strings.TrimRight(mark+indented(t.of(item), len(mark)), blanks)
	}

	return strings.Join(lines, "\n")
}

// indented moves every line but the first, and leaves the empty ones empty.
func indented(text string, columns int) string {
	lines := strings.Split(text, "\n")
	for i := range lines {
		if i > 0 && lines[i] != "" {
			lines[i] = strings.Repeat(" ", columns) + lines[i]
		}
	}

	return strings.Join(lines, "\n")
}

func (t plainText) rows(table *block) string {
	rows := make([]string, len(table.lines))
	for i, line := range table.lines {
		row := cells(line)
		for j := range row {
			row[j] = t.words(table, row[j])
		}
		rows[i] = joinFilled(row[:min(len(row), table.columns)], " | ")
	}

	return joinFilled(rows, "\n")
}

func (t plainText) words(b *block, text string) string {
	reader := newInline(text, t.addresses)
	if b.inItem {
		reader.readTask()
	}

	return reader.read()
}
