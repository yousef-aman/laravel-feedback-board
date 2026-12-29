package markdown

import (
	"fmt"
	"html"
	"regexp"
	"strconv"
	"strings"
	"unicode/utf8"

	"golang.org/x/text/cases"
)

const (
	maxLabel       = 999
	maxParentheses = 32

	entityPattern = `&(?i:#x[a-f0-9]{1,6}|#[0-9]{1,7}|[a-z][a-z0-9]{1,31});`
	pathPattern   = `(?:[\p{L}\p{N}._~!$&'()*+,;=:@-]|%[0-9a-f]{2}`
)

var (
	entity         = regexp.MustCompile(entityPattern)
	entityHere     = regexp.MustCompile(`^` + entityPattern)
	escaped        = regexp.MustCompile("\\\\([!-/:-@\\[-`{-~])")
	brokenInURL    = regexp.MustCompile(`(?i)%[0-9a-f]{2}|%|[^a-z0-9!#$%&'()*+,\-./:;=?@_~]+`)
	labelSpaces    = regexp.MustCompile(`[ \t\r\n]+`)
	mailDomain     = regexp.MustCompile(`(?i)^[a-z0-9\-_]+\.[a-z0-9\-_.]+`)
	gapHere        = regexp.MustCompile(`^ *(?:\n *)?`)
	angledHere     = regexp.MustCompile(`^<(?:[^<>\n\\\x00]|\\.)*>`)
	linkTitle      = regexp.MustCompile(`^(?:"(?:[^"\\\x00]|\\(?s:.))*"|'(?:[^'\\\x00]|\\(?s:.))*'|\((?:[^()\\\x00]|\\(?s:.))*\))`)
	mailInBrackets = regexp.MustCompile("(?i)^<([a-z0-9.!#$%&'*+/=?^_`{|}~-]+@[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?" +
		`(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*)>`)
	addressInBrackets = regexp.MustCompile(`(?i)^<([a-z][a-z0-9.+-]{1,31}:[^<>\x00-\x20]*)>`)
	bare              = regexp.MustCompile(`(?i)^(?:(?:https?|ftp)://(?:[\p{L}\p{N}_.%-]+(?::[\p{L}\p{N}_.%-]+)?@)?|www\.)` +
		`(?:(?:[\p{L}\p{N}\p{S}\p{M}_-]+\.)+(?:xn--[a-z0-9-]+|[\p{L}\p{N}\p{M}]+)|[a-z0-9_-]+)\.?(?::[0-9]+)?` +
		`(?:/` + pathPattern + `)*)*(?:\?` + pathPattern + `|[/?\[\]])*)?(?:#` + pathPattern + `|[/?])*)?`)
)

// targetAt reads the (address "title") behind the label of a link.
func targetAt(text string, at int) (address string, end int, ok bool) {
	if !strings.HasPrefix(text[at:], "(") {
		return "", 0, false
	}
	at++
	at += len(gapHere.FindString(text[at:]))
	if strings.HasPrefix(text[at:], "<") {
		address = angledHere.FindString(text[at:])
		if address == "" {
			return "", 0, false
		}
		at += len(address)
		address = address[1 : len(address)-1]
	} else {
		length := addressEnd(text[at:])
		if length < 0 {
			return "", 0, false
		}
		address = text[at : at+length]
		at += length
	}

	if gap := len(gapHere.FindString(text[at:])); gap > 0 {
		at += gap
		if title := linkTitle.FindString(text[at:]); title != "" {
			at += len(title)
			at += len(gapHere.FindString(text[at:]))
		}
	}
	if !strings.HasPrefix(text[at:], ")") {
		return "", 0, false
	}

	return encoded(unescaped(address)), at + 1, true
}

// addressEnd is where an address without angle brackets ends: at a space, or at a parenthesis that it did not open.
// It is negative for what is no address.
func addressEnd(text string) int {
	depth, at := 0, 0
	for ; at < len(text); at++ {
		switch char := text[at]; {
		case char == '\\' && at+1 < len(text) && strings.IndexByte(punctuation, text[at+1]) >= 0:
			at++
		case char == '(':
			if depth++; depth > maxParentheses {
				return -1
			}
		case char == ')' && depth == 0:
			return at
		case char == ')':
			depth--
		case char == ' ' || char >= '\t' && char <= '\r':
			if depth != 0 || at == 0 {
				return -1
			}

			return at
		}
	}
	if depth != 0 || at == 0 {
		return -1
	}

	return at
}

// labelAt is the label in brackets that the text starts with.
func labelAt(text string) string {
	if !strings.HasPrefix(text, "[") {
		return ""
	}
	for at, characters := 1, 0; at < len(text) && characters <= maxLabel; characters++ {
		switch text[at] {
		case ']':
			return text[1:at]
		case '[':
			return ""
		case '\\':
			if at++; at == len(text) || text[at] == '\n' {
				return ""
			}
		}
		_, size := utf8.DecodeRuneInString(text[at:])
		at += size
	}

	return ""
}

// labelKey is how the labels of references are compared: without case and with single spaces.
func labelKey(label string) string {
	return cases.Fold().String(labelSpaces.ReplaceAllString(strings.Trim(label, blanks), " "))
}

// mailAddresses tells where the bare mail addresses start and end. They are found from the "@", so a long word costs no time.
func mailAddresses(text string) [][2]int {
	var found [][2]int
	from := 0
	for at := 0; at < len(text); at++ {
		if text[at] != '@' {
			continue
		}
		start := at
		for start > from && isInMail(text[start-1]) {
			start--
		}
		domain := mailDomain.FindString(text[at+1:])
		if start == at || domain == "" {
			continue
		}
		from = at + 1 + len(domain)
		if last := domain[len(domain)-1]; last != '-' && last != '_' {
			found = append(found, [2]int{start, at + 1 + len(strings.TrimSuffix(domain, "."))})
		}
	}

	return found
}

func isInMail(char byte) bool {
	return char >= 'a' && char <= 'z' || char >= 'A' && char <= 'Z' || char >= '0' && char <= '9' || strings.IndexByte(".-_+", char) >= 0
}

// bareAddress is the address without any brackets that starts there. It leaves out the marks of the sentence around it.
func bareAddress(text string, at int) string {
	if at > 0 && strings.IndexByte(" \t\n\v\f\r*_~(", text[at-1]) < 0 {
		return ""
	}
	found := bare.FindString(text[at:])
	if found == "" {
		return ""
	}

	return withoutEndOfSentence(found)
}

// withoutEndOfSentence takes the marks, the entities and the closing brackets of the sentence off the end, one by one.
func withoutEndOfSentence(url string) string {
	extra := strings.Count(url, ")") - strings.Count(url, "(")
	for url != "" {
		last := len(url) - 1
		switch {
		case url[last] == ')' && extra > 0:
			extra--
			url = url[:last]
		case url[last] == ';':
			name := strings.TrimRightFunc(url[:last], isLetterOrDigit)
			if len(name) < last && strings.HasSuffix(name, "&") {
				last = len(name) - 1
			}
			url = url[:last]
		case strings.IndexByte("?!.,:*_~'\"", url[last]) >= 0:
			url = url[:last]
		default:
			return url
		}
	}

	return url
}

func isLetterOrDigit(char rune) bool {
	return char >= 'a' && char <= 'z' || char >= 'A' && char <= 'Z' || char >= '0' && char <= '9'
}

func unescaped(text string) string {
	return entity.ReplaceAllStringFunc(escaped.ReplaceAllString(text, "$1"), decoded)
}

func decoded(entity string) string {
	name := entity[1 : len(entity)-1]
	if number, ok := strings.CutPrefix(name, "#"); ok {
		base := 10
		if hexadecimal := strings.TrimLeft(number, "xX"); hexadecimal != number {
			number, base = hexadecimal, 16
		}
		code, _ := strconv.ParseInt(number, base, 32)
		if code == 0 || !utf8.ValidRune(rune(code)) {
			return "\uFFFD"
		}

		return string(rune(code))
	}
	character := html.UnescapeString(entity)
	// Only the start of the name is one that HTML knows.
	if strings.HasSuffix(character, ";") && character != ";" {
		return entity
	}

	return character
}

func encoded(url string) string {
	return brokenInURL.ReplaceAllStringFunc(url, func(part string) string {
		if len(part) == 3 && part[0] == '%' {
			return part
		}
		var written strings.Builder
		for _, char := range []byte(part) {
			fmt.Fprintf(&written, "%%%02X", char)
		}

		return written.String()
	})
}
