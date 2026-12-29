package markdown

import "strings"

const tabWidth = 4

// line is read from left to right. A tab reaches the next multiple of four columns, and can be used up in parts.
type line struct {
	text   string
	at     int
	column int
	inTab  bool
}

// indent counts the columns of white space ahead.
func (l *line) indent() int {
	column := l.column
	for _, char := range []byte(l.text[l.at:]) {
		width := widthAt(char, column)
		if width == 0 {
			break
		}
		column += width
	}

	return column - l.column
}

func widthAt(char byte, column int) int {
	switch char {
	case ' ':
		return 1
	case '\t':
		return tabWidth - column%tabWidth
	default:
		return 0
	}
}

// ahead is the rest without the white space in front of it.
func (l *line) ahead() string {
	return strings.TrimLeft(l.text[l.at:], " \t")
}

func (l *line) blank() bool {
	return l.ahead() == ""
}

// rest has spaces in place of a tab that is used up in part.
func (l *line) rest() string {
	if !l.inTab {
		return l.text[l.at:]
	}

	return strings.Repeat(" ", tabWidth-l.column%tabWidth) + l.text[l.at+1:]
}

// skip uses up white space, at most so many columns.
func (l *line) skip(columns int) {
	for columns > 0 && l.at < len(l.text) {
		width := widthAt(l.text[l.at], l.column)
		if width == 0 {
			return
		}
		l.inTab = width > columns
		l.column += min(width, columns)
		if !l.inTab {
			l.at++
		}
		columns -= width
	}
}

// take uses up a mark with the white space in front of it.
func (l *line) take(mark int) {
	l.skip(l.indent())
	l.at += mark
	l.column += mark
}
