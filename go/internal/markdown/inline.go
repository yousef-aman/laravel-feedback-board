package markdown

import (
	"regexp"
	"slices"
	"strings"
	"unicode"
	"unicode/utf8"
)

// piece is a part of a paragraph: a text, or a run of marks.
type piece struct {
	text string
	// label is the text without the addresses of its links, as a link cannot be inside another one.
	label string
	marks *run
}

func (p piece) String() string {
	if p.marks != nil {
		return strings.Repeat(string(p.marks.char), p.marks.left)
	}

	return p.text
}

// run is a row of the same mark that may format what stands between it and another one.
type run struct {
	char   byte
	length int
	left   int // the marks that are text, as far as is known
	opens  bool
	closes bool
}

type bracket struct {
	piece  int // where it is in the pieces
	from   int // where its label starts in the text
	image  bool
	active bool
}

type inline struct {
	text      string
	addresses map[string]string
	at        int
	plain     int // where the text starts that is in no piece yet
	pieces    []piece
	brackets  []bracket
	mails     [][2]int
	ticks     map[int][]int
	absent    map[string]bool
}

const (
	attribute = `[\t-\r ]+[A-Za-z_:][A-Za-z0-9:._-]*(?:[\t-\r ]*=[\t-\r ]*(?:[^"'=<>\x60\x00-\x20]+|'[^']*'|"[^"]*"))?`
	tag       = `(?:<[A-Za-z][A-Za-z0-9-]*(?:` + attribute + `)*[\t-\r ]*/?>|</[A-Za-z][A-Za-z0-9-]*[\t-\r ]*>)`

	punctuation = "!\"#$%&'()*+,-./:;<=>?@[\\]^_`{|}~"
)

var (
	tagHere     = regexp.MustCompile(`^` + tag)
	declaration = regexp.MustCompile(`(?i)^<![a-z]`)
	taskMark    = regexp.MustCompile(`^\[[ xX]\][ \t-\r]`)
	tickRun     = regexp.MustCompile("`+")
)

func newInline(text string, addresses map[string]string) *inline {
	text = strings.Trim(text, blanks)

	return &inline{
		text:      text,
		addresses: addresses,
		mails:     mailAddresses(text),
		ticks:     ticksOf(text),
		absent:    map[string]bool{},
	}
}

// ticksOf tells where the runs of backticks start, by their length.
func ticksOf(text string) map[int][]int {
	runs := map[int][]int{}
	for _, at := range tickRun.FindAllStringIndex(text, -1) {
		runs[at[1]-at[0]] = append(runs[at[1]-at[0]], at[0])
	}

	return runs
}

// readTask reads the box that a list item can start with.
func (p *inline) readTask() {
	if taskMark.MatchString(p.text) {
		p.push(strings.ToLower(p.text[:3]))
		p.at, p.plain = 3, 3
	}
}

func (p *inline) read() string {
	for p.at < len(p.text) {
		start := p.at
		for len(p.mails) > 0 && p.mails[0][0] < start {
			p.mails = p.mails[1:]
		}
		if len(p.mails) > 0 && p.mails[0][0] == start {
			p.at = p.mails[0][1]

			continue
		}
		if strings.IndexByte("\n`\\&<[!]*_~hHfFwW", p.text[start]) < 0 {
			p.at++

			continue
		}
		p.flush()
		if p.special(); p.at == start {
			p.at++
		} else {
			p.plain = p.at
		}
	}
	p.flush()
	format(p.pieces)

	return textOf(p.pieces)
}

func (p *inline) flush() {
	if p.plain < p.at {
		p.push(p.text[p.plain:p.at])
		p.plain = p.at
	}
}

func (p *inline) push(text string) {
	p.pieces = append(p.pieces, piece{text: text, label: text})
}

func textOf(pieces []piece) string {
	var text strings.Builder
	for _, piece := range pieces {
		text.WriteString(piece.String())
	}

	return text.String()
}

// special reads what has a meaning at the current place, and stays there when it is plain text.
func (p *inline) special() {
	rest := p.text[p.at:]
	switch rest[0] {
	case '\n':
		if p.at > 0 && p.text[p.at-1] == ' ' {
			last := &p.pieces[len(p.pieces)-1]
			last.text = strings.TrimRight(last.text, " ")
			last.label = last.text
		}
		p.push("\n")
		p.at++
	case '`':
		p.code()
	case '\\':
		if len(rest) > 1 && (rest[1] == '\n' || strings.IndexByte(punctuation, rest[1]) >= 0) {
			p.push(rest[1:2])
			p.at += 2
		}
	case '&':
		if entity := entityHere.FindString(rest); entity != "" {
			p.push(decoded(entity))
			p.at += len(entity)
		}
	case '<':
		p.angled()
	case '!':
		if strings.HasPrefix(rest, "![") {
			p.openBracket(2)
		}
	case '[':
		p.openBracket(1)
	case ']':
		p.closeBracket()
	case '*', '_', '~':
		marks := runAt(p.text, p.at)
		p.pieces = append(p.pieces, piece{marks: marks})
		p.at += marks.length
	default:
		if address := bareAddress(p.text, p.at); address != "" {
			p.push(address)
			p.at += len(address)
		}
	}
}

func (p *inline) code() {
	from := p.at + len(tickRun.FindString(p.text[p.at:]))
	length := from - p.at
	starts := p.ticks[length]
	for len(starts) > 0 && starts[0] < from {
		starts = starts[1:]
	}
	p.ticks[length] = starts
	if len(starts) == 0 {
		p.push(p.text[p.at:from])
		p.at = from

		return
	}

	code := strings.ReplaceAll(p.text[from:starts[0]], "\n", " ")
	if len(code) > 1 && strings.HasPrefix(code, " ") && strings.HasSuffix(code, " ") && strings.Trim(code, " ") != "" {
		code = code[1 : len(code)-1]
	}
	p.push(code)
	p.at = starts[0] + length
}

// angled reads an address or HTML, which is a text here.
func (p *inline) angled() {
	rest := p.text[p.at:]
	if found := mailInBrackets.FindStringSubmatch(rest); found != nil {
		p.push(found[1])
		p.at += len(found[0])

		return
	}
	if found := addressInBrackets.FindStringSubmatch(rest); found != nil {
		p.pushLink(found[1], encoded(found[1]))
		p.at += len(found[0])

		return
	}
	if end := p.htmlEnd(); end > p.at {
		p.push(p.text[p.at:end])
		p.at = end
	}
}

func (p *inline) htmlEnd() int {
	rest := p.text[p.at:]
	switch {
	case strings.HasPrefix(rest, "<!-->"):
		return p.at + 5
	case strings.HasPrefix(rest, "<!--->"):
		return p.at + 6
	case strings.HasPrefix(rest, "<!--"):
		return p.after("-->", 4)
	case strings.HasPrefix(rest, "<?"):
		return p.after("?>", 2)
	case strings.HasPrefix(rest, "<![CDATA["):
		return p.after("]]>", 9)
	case declaration.MatchString(rest):
		return p.after(">", 3)
	default:
		return p.at + len(tagHere.FindString(rest))
	}
}

// after is the end of a mark, looked for behind so many characters. One that is missing once is not looked for again.
func (p *inline) after(end string, characters int) int {
	from := p.at + characters
	if p.absent[end] || from > len(p.text) {
		return p.at
	}
	found := strings.Index(p.text[from:], end)
	if found < 0 {
		p.absent[end] = true

		return p.at
	}

	return from + found + len(end)
}

func (p *inline) pushLink(label, address string) {
	text := label
	switch address {
	case "", label, "mailto:" + label, "http://" + label, "https://" + label:
	default:
		if text = address; label != "" {
			text = label + " (" + address + ")"
		}
	}
	p.pieces = append(p.pieces, piece{text: text, label: label})
}

func (p *inline) openBracket(length int) {
	mark := p.text[p.at : p.at+length]
	p.at += length
	p.brackets = append(p.brackets, bracket{piece: len(p.pieces), from: p.at, image: length == 2, active: true})
	p.push(mark)
}

func (p *inline) closeBracket() {
	if len(p.brackets) == 0 {
		return
	}
	open := p.brackets[len(p.brackets)-1]
	p.brackets = p.brackets[:len(p.brackets)-1]
	if !open.image && !open.active {
		return
	}
	address, end, ok := targetAt(p.text, p.at+1)
	if !ok {
		if address, end, ok = p.reference(open); !ok {
			return
		}
	}

	inside := p.pieces[open.piece+1:]
	format(inside)
	for i := range inside {
		inside[i].text = inside[i].label
	}
	label := textOf(inside)
	p.pieces = p.pieces[:open.piece]
	p.at = end
	if open.image {
		p.push(label)

		return
	}
	p.pushLink(label, address)
	for i := range slices.Backward(p.brackets) {
		// Below one that is off, the others are off already.
		if !p.brackets[i].active {
			break
		}
		p.brackets[i].active = false
	}
}

// reference finds the address of [label][name], [label][] or [label], which ends at the current place.
func (p *inline) reference(open bracket) (address string, end int, ok bool) {
	if len(p.addresses) == 0 {
		return "", 0, false
	}
	end = p.at + 1
	label := ""
	if p.at-open.from <= maxLabel {
		label = p.text[open.from:p.at]
	}
	if name := labelAt(p.text[end:]); name != "" {
		label = name
		end += len(name) + 2
	} else if strings.HasPrefix(p.text[end:], "[]") {
		end += 2
	}
	address, ok = p.addresses[labelKey(label)]

	return address, end, ok
}

func runAt(text string, at int) *run {
	char := text[at]
	end := at
	for end < len(text) && text[end] == char {
		end++
	}
	before, after := '\n', '\n'
	if at > 0 {
		before, _ = utf8.DecodeLastRuneInString(text[:at])
	}
	if end < len(text) {
		after, _ = utf8.DecodeRuneInString(text[end:])
	}
	leans := !isSpace(after) && (!isMark(after) || isSpace(before) || isMark(before))
	follows := !isSpace(before) && (!isMark(before) || isSpace(after) || isMark(after))

	return &run{
		char:   char,
		length: end - at,
		left:   end - at,
		opens:  leans && (char != '_' || !follows || isMark(before)),
		closes: follows && (char != '_' || !leans || isMark(after)),
	}
}

func isSpace(char rune) bool {
	return char >= '\t' && char <= '\r' || unicode.Is(unicode.Z, char)
}

func isMark(char rune) bool {
	return unicode.IsPunct(char) || unicode.IsSymbol(char)
}

// format uses up the marks that belong together.
func format(pieces []piece) {
	type kind struct {
		char   byte
		opens  bool
		length int
	}
	type opener struct {
		*run
		order int
	}
	var openers []opener
	// For a kind of closer that found nothing, the openers before this one need not be tried again.
	floors := map[kind]int{}
	order := 0
	for _, piece := range pieces {
		closer := piece.marks
		if closer == nil {
			continue
		}
		for closer.closes && closer.left > 0 {
			kind := kind{closer.char, closer.opens, closer.length % 3}
			if closer.char == '~' {
				kind.opens, kind.length = false, min(closer.left, 3)
			}
			match := len(openers) - 1
			used := 0
			for ; match >= 0 && openers[match].order >= floors[kind]; match-- {
				if used = together(openers[match].run, closer); used > 0 {
					break
				}
			}
			if used == 0 {
				floors[kind] = order

				break
			}
			openers[match].left -= used
			closer.left -= used
			if openers[match].left > 0 {
				match++
			}
			openers = openers[:match]
		}
		if closer.opens && closer.left > 0 {
			openers = append(openers, opener{closer, order})
			order++
		}
	}
}

// together counts the marks of both runs that format what is between them.
func together(opener, closer *run) int {
	switch {
	case opener.char != closer.char:
		return 0
	case closer.char == '~':
		if opener.left != closer.left || closer.left > 2 {
			return 0
		}

		return closer.left
	case (opener.closes || closer.opens) && closer.length%3 != 0 && (opener.length+closer.length)%3 == 0:
		return 0
	default:
		return min(opener.left, closer.left, 2)
	}
}
