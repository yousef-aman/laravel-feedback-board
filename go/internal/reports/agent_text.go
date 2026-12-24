package reports

import (
	"fmt"
	"net/url"
	"regexp"
	"strings"
	"unicode"
	"unicode/utf8"

	"golang.org/x/text/unicode/norm"
)

var (
	lineEndings = strings.NewReplacer("\r\n", "\n", "\r", "\n")
	// joiners are a part of Persian, Hindi and Khmer words, and of many emoji.
	joiners = strings.NewReplacer("\u200B", "", "\u200C", "", "\u200D", "")
	// fullStops are read as a dot in the name of a host.
	fullStops = strings.NewReplacer("\u3002", ".", "\u06D4", ".")

	link      = regexp.MustCompile(`(?i)[a-z][a-z0-9+.\-]*://\S*`)
	appScheme = regexp.MustCompile(`(?i)(?:^|[^\p{L}\p{N}])(?:javascript|data|vbscript|file|tel|sms|mailto|callto|intent|whatsapp|tg|skype):\S`)
	address   = regexp.MustCompile(`(?i)^www\.` +
		`|@[\p{L}\p{N}\-]+\.[\p{L}\p{N}]` +
		`|^\d{1,3}(?:\.\d{1,3}){3}(?:/.*)?$` +
		`|^(?:[\p{L}\p{N}\p{M}\-]+\.)+(?:[\p{L}\p{M}]{2,}|xn--[a-z0-9\-]+)(?:/.*)?$`)
)

// AgentText tidies the reply that an agent wrote. It gives a [Problem] for a text that hides something, or that leads
// its reader out of the app.
func AgentText(text, appURL string, maxChars int) (string, error) {
	text = strings.TrimSpace(lineEndings.Replace(text))
	visible := strings.TrimSpace(joiners.Replace(text))
	switch {
	case visible == "":
		return "", Problem("The reply is empty.")
	case utf8.RuneCountInString(text) > maxChars:
		return "", Problem(fmt.Sprintf("The reply is too long: at most %d characters.", maxChars))
	case strings.ContainsFunc(visible, func(r rune) bool { return unicode.Is(unicode.Cf, r) }):
		return "", Problem("The reply must be plain text without direction control characters.")
	// A joiner can hide an address, or make another host look like the app's.
	case leadsOutside(text, appURL), leadsOutside(visible, appURL):
		return "", Problem("The reply must not contain links or addresses outside this app.")
	}

	return text, nil
}

func leadsOutside(text, appURL string) bool {
	for word := range strings.FieldsSeq(fullStops.Replace(norm.NFKC.String(text))) {
		for _, found := range link.FindAllString(word, -1) {
			if !inApp(strings.TrimRight(found, ".,:;!?)]}>\"'`*_~»”،؛؟"), appURL) {
				return true
			}
		}
		rest := link.ReplaceAllString(word, " ")
		for piece := range strings.FieldsFuncSeq(rest, func(r rune) bool { return strings.ContainsRune(" []()<>{}\"'`|,;!?،؛؟«»“”", r) }) {
			if appScheme.MatchString(piece) {
				return true
			}
			// Note:evil.com is an address too.
			for part := range strings.SplitSeq(piece, ":") {
				if address.MatchString(strings.Trim(part, `.:*_~-/\`)) {
					return true
				}
			}
		}
	}

	return false
}

func inApp(link, appURL string) bool {
	app, err := url.Parse(appURL)
	if err != nil || app.Hostname() == "" {
		return false
	}
	target, err := url.Parse(link)

	return err == nil && target.Scheme == "https" && target.User == nil && strings.EqualFold(target.Host, app.Hostname())
}
