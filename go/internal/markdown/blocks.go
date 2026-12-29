package markdown

import (
	"regexp"
	"strconv"
	"strings"
)

type kind int

const (
	document kind = iota
	quote
	list
	item
	paragraph
	heading
	code
	rawHTML
	table
	rule
)

type block struct {
	kind     kind
	children []*block
	lines    []string

	inItem  bool           // a paragraph
	ordered bool           // a list
	start   int            // of an ordered list
	mark    string         // of the items of a list
	indent  int            // of an item or a fenced code
	fence   string         // of a code, empty for one that is indented
	end     *regexp.Regexp // of a piece of HTML that does not end at an empty line
	columns int            // of a table
}

func (b *block) holds(child kind) bool {
	switch b.kind {
	case list:
		return child == item
	case document, quote, item:
		return child != item
	default:
		return false
	}
}

// mayStart tells whether a line can start a block inside this one, or in the place of a paragraph.
func (b *block) mayStart() bool {
	return b.kind == paragraph || b.holds(paragraph) || b.kind == list
}

// maxDepth is how deep blocks can nest, as every line is held against all the open ones.
const maxDepth = 20

var (
	ruleLine     = regexp.MustCompile(`^(?:(?:\*[ \t]*){3,}|(?:_[ \t]*){3,}|(?:-[ \t]*){3,})$`)
	headingStart = regexp.MustCompile(`^(#{1,6})(?:[ \t]|$)`)
	underline    = regexp.MustCompile(`^(?:=+|-+)[ \t]*$`)
	fenceStart   = regexp.MustCompile("^(?:(`{3,})[^`]*|(~{3,}).*)$")
	fenceEnd     = regexp.MustCompile("^(`{3,}|~{3,})[ \t]*$")
	listMark     = regexp.MustCompile(`^(?:([*+-])|(\d{1,9})([.)]))(?:[ \t]|$)`)
	columnLine   = regexp.MustCompile(`^[ \t]*:?-+:?[ \t]*$`)
	tagLine      = regexp.MustCompile(`^` + tag + `[\t-\r ]*$`)
	definition   = regexp.MustCompile(`^\[((?:[^\\\[\]]|\\(?s:.))+)\]:[ \t]*\n?[ \t]*(<(?:[^<>\n\\]|\\.)*>|[^\t-\r <][^\t-\r ]*)` +
		`(?:(?:[ \t]+\n?|\n)[ \t]*(?:"(?:[^"\\]|\\(?s:.))*"|'(?:[^'\\]|\\(?s:.))*'|\((?:[^()\\]|\\(?s:.))*\)))?[ \t]*(?:\n|$)`)
)

var htmlBlocks = []struct{ start, end *regexp.Regexp }{
	{regexp.MustCompile(`(?i)^<(?:script|pre|textarea|style)(?:[\t-\r ]|>|$)`), regexp.MustCompile(`(?i)</(?:script|pre|textarea|style)>`)},
	{regexp.MustCompile(`^<!--`), regexp.MustCompile(`-->`)},
	{regexp.MustCompile(`^<\?`), regexp.MustCompile(`\?>`)},
	{regexp.MustCompile(`(?i)^<![a-z]`), regexp.MustCompile(`>`)},
	{regexp.MustCompile(`(?i)^<!\[CDATA\[`), regexp.MustCompile(`\]\]>`)},
	{regexp.MustCompile(`(?i)^</?(?:address|article|aside|base|basefont|blockquote|body|caption|center|col|colgroup|dd|details|dialog|dir|div|dl|dt|` +
		`fieldset|figcaption|figure|footer|form|frame|frameset|h[1-6]|head|header|hr|html|iframe|legend|li|link|main|menu|menuitem|nav|noframes|` +
		`ol|optgroup|option|p|param|section|source|summary|table|tbody|td|tfoot|th|thead|title|tr|track|ul)(?:[\t-\r ]|/?>|$)`), nil},
}

type parser struct {
	open      []*block
	addresses map[string]string
}

// parse also gives the addresses that the text defines for its links, by their labels.
func parse(text string) (*block, map[string]string) {
	text = strings.NewReplacer("\r\n", "\n", "\r", "\n", "\x00", "\uFFFD").Replace(strings.TrimPrefix(text, "\uFEFF"))
	root := &block{kind: document}
	p := parser{open: []*block{root}, addresses: map[string]string{}}
	for text := range strings.SplitSeq(text, "\n") {
		p.read(&line{text: text})
	}
	p.closeTo(0)

	return root, p.addresses
}

func (p *parser) last() *block {
	return p.open[len(p.open)-1]
}

// closeTo ends the open blocks after the first so many.
func (p *parser) closeTo(count int) {
	for len(p.open) > count {
		if last := p.last(); last.kind == paragraph {
			p.takeDefinitions(last)
		}
		p.open = p.open[:len(p.open)-1]
	}
}

func (p *parser) add(b *block) {
	for !p.last().holds(b.kind) {
		p.closeTo(len(p.open) - 1)
	}
	b.inItem = b.kind == paragraph && p.last().kind == item
	p.last().children = append(p.last().children, b)
	p.open = append(p.open, b)
}

// takeDefinitions takes the addresses of references out of the start of a paragraph, and tells whether text is left.
func (p *parser) takeDefinitions(b *block) bool {
	text := strings.Join(b.lines, "\n")
	for strings.HasPrefix(text, "[") {
		found := definition.FindStringSubmatch(text)
		if found == nil {
			break
		}
		label, address := labelKey(found[1]), found[2]
		if label == "" || len([]rune(found[1])) > maxLabel {
			break
		}
		if angled, ok := strings.CutPrefix(address, "<"); ok {
			address = strings.TrimSuffix(angled, ">")
		} else if addressEnd(address) != len(address) {
			break
		}
		if _, known := p.addresses[label]; !known {
			p.addresses[label] = encoded(unescaped(address))
		}
		text = text[len(found[0]):]
	}
	b.lines = nil
	if text != "" {
		b.lines = strings.Split(text, "\n")
	}

	return text != ""
}

func (p *parser) read(l *line) {
	kept := 1
	for ; kept < len(p.open); kept++ {
		goesOn, ended := p.open[kept].goesOn(l)
		if ended {
			p.closeTo(kept)

			return
		}
		if !goesOn {
			break
		}
	}

	started := false
	for !l.blank() && kept <= maxDepth && p.open[kept-1].mayStart() {
		found, whole := p.start(l, kept)
		if whole {
			return
		}
		if !found {
			break
		}
		started, kept = true, len(p.open)
	}

	if !started && !l.blank() && p.isMore() {
		p.last().lines = append(p.last().lines, l.ahead())

		return
	}

	p.closeTo(kept)
	switch last := p.last(); {
	case last.kind == code:
		l.skip(last.indent)
		last.lines = append(last.lines, l.rest())
	case last.kind == rawHTML:
		last.lines = append(last.lines, l.rest())
		if last.end != nil && last.end.MatchString(l.rest()) {
			p.closeTo(kept - 1)
		}
	case !l.blank():
		p.add(&block{kind: paragraph, lines: []string{l.ahead()}})
	}
}

// goesOn tells whether the open block goes on in the line, or ended with it.
func (b *block) goesOn(l *line) (goesOn, ended bool) {
	switch b.kind {
	case quote:
		if l.indent() >= tabWidth || !strings.HasPrefix(l.ahead(), ">") {
			return false, false
		}
		l.take(1)
		l.skip(1)

		return true, false
	case list:
		return true, false
	case item:
		if l.blank() {
			l.skip(l.indent())

			return len(b.children) > 0, false
		}
		if l.indent() < b.indent {
			return false, false
		}
		l.skip(b.indent)

		return true, false
	case code:
		if b.fence != "" {
			end := fenceEnd.FindStringSubmatch(l.ahead())

			return true, end != nil && l.indent() < tabWidth && strings.HasPrefix(end[1], b.fence)
		}
		if l.indent() < tabWidth && !l.blank() {
			return false, false
		}
		l.skip(tabWidth)

		return true, false
	case rawHTML:
		return b.end != nil || !l.blank(), false
	case paragraph:
		return !l.blank(), false
	case table:
		return strings.Contains(l.text, "|"), false
	default:
		return false, false
	}
}

// isMore tells whether a line that starts nothing belongs to the last block, for which it needs no marks of the quote or
// the list around it.
func (p *parser) isMore() bool {
	return p.last().kind == paragraph || p.last().kind == table
}

// start opens the block that a line starts after the first kept ones. It may use up the whole line.
func (p *parser) start(l *line, kept int) (found, whole bool) {
	ahead := l.ahead()
	var text *block
	if inside := p.open[kept-1]; inside.kind == paragraph {
		text = inside
	}
	if l.indent() >= tabWidth {
		if p.last().kind == paragraph {
			found = text != nil && p.startTable(text, ahead)

			return found, found
		}
		l.skip(tabWidth)
		p.begin(kept, &block{kind: code})

		return true, false
	}

	if ahead[0] == '>' {
		l.take(1)
		l.skip(1)
		p.begin(kept, &block{kind: quote})

		return true, false
	}
	if marks := headingStart.FindStringSubmatch(ahead); marks != nil {
		p.begin(kept, &block{kind: heading, lines: []string{headingText(ahead[len(marks[1]):])}})

		return true, true
	}
	if text != nil && underline.MatchString(ahead) && p.takeDefinitions(text) {
		p.replace(nil, &block{kind: heading, lines: text.lines})

		return true, true
	}
	if marks := fenceStart.FindStringSubmatch(ahead); marks != nil {
		p.begin(kept, &block{kind: code, fence: marks[1] + marks[2], indent: l.indent()})

		return true, true
	}
	for _, kind := range htmlBlocks {
		if kind.start.MatchString(ahead) {
			p.begin(kept, &block{kind: rawHTML, end: kind.end})

			return true, false
		}
	}
	if !p.isMore() && tagLine.MatchString(ahead) {
		p.begin(kept, &block{kind: rawHTML})

		return true, false
	}
	if ruleLine.MatchString(ahead) {
		p.begin(kept, &block{kind: rule})

		return true, true
	}
	if p.startItem(l, kept, text) {
		return true, false
	}
	found = text != nil && p.startTable(text, ahead)

	return found, found
}

func (p *parser) begin(kept int, b *block) {
	p.closeTo(kept)
	p.add(b)
}

// replace puts a block in the place of the open paragraph whose text it takes, after what stays of that one.
func (p *parser) replace(stays []string, b *block) {
	p.open = p.open[:len(p.open)-1]
	parent := p.last()
	parent.children = parent.children[:len(parent.children)-1]
	if len(stays) > 0 {
		p.add(&block{kind: paragraph, lines: stays})
	}
	p.add(b)
}

func (p *parser) startItem(l *line, kept int, text *block) bool {
	ahead := l.ahead()
	found := listMark.FindStringSubmatch(ahead)
	if found == nil {
		return false
	}
	bullet, digits, delimiter := found[1], found[2], found[3]
	mark := len(bullet + digits + delimiter)
	number, _ := strconv.Atoi(digits)
	empty := strings.Trim(ahead[mark:], " \t") == ""
	// Inside a text, any other number is more likely part of it.
	if text != nil && (empty || digits != "" && number != 1) && p.takeDefinitions(text) {
		return false
	}

	indent := l.indent() + mark
	l.take(mark)
	padding := l.indent()
	if empty || padding > tabWidth {
		padding = 1
	}
	l.skip(padding)
	p.closeTo(kept)
	if last := p.last(); last.kind != list || last.mark != bullet+delimiter {
		p.add(&block{kind: list, ordered: digits != "", start: number, mark: bullet + delimiter})
	}
	p.add(&block{kind: item, indent: indent + padding})

	return true
}

// startTable makes a table of the last line of a paragraph and the line below it.
func (p *parser) startTable(text *block, ahead string) bool {
	columns := columnsOf(ahead)
	above := len(text.lines) - 1
	if columns == 0 || above < 0 || len(cells(text.lines[above])) != columns || !p.takeDefinitions(text) {
		return false
	}
	above = len(text.lines) - 1
	p.replace(text.lines[:above], &block{kind: table, columns: columns, lines: text.lines[above:]})

	return true
}

// columnsOf counts the columns that the second line of a table gives it. Any other line gives none.
func columnsOf(ahead string) int {
	if !strings.ContainsRune("|:-", rune(ahead[0])) || !strings.Contains(ahead, "|") {
		return 0
	}
	columns := strings.Split(strings.TrimSuffix(strings.TrimPrefix(strings.Trim(ahead, blanks), "|"), "|"), "|")
	for _, column := range columns {
		if !columnLine.MatchString(column) {
			return 0
		}
	}

	return len(columns)
}

func cells(row string) []string {
	row = strings.TrimPrefix(strings.Trim(row, blanks), "|")
	var found []string
	var cell strings.Builder
	for i := 0; i < len(row); i++ {
		switch {
		case strings.HasPrefix(row[i:], `\|`):
			i++
			cell.WriteByte('|')
		case row[i] == '|':
			found = append(found, cell.String())
			cell.Reset()
		default:
			cell.WriteByte(row[i])
		}
	}
	if cell.Len() > 0 {
		found = append(found, cell.String())
	}

	return found
}

// headingText leaves out the number signs that may close a heading.
func headingText(text string) string {
	text = strings.TrimRight(text, " \t")
	open := strings.TrimRight(text, "#")
	if open == "" || strings.HasSuffix(open, " ") || strings.HasSuffix(open, "\t") {
		return open
	}

	return text
}
