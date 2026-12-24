package notifications

import (
	"context"
	"strconv"
	"strings"
	"unicode"

	"go.laravel.com/lang"
	"go.laravel.com/mail"
	"go.laravel.com/notification"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

// letter is a mail about a report. Its texts are named after the kind, such as mail.resolved_line.
type letter struct {
	texts  *texts.Catalog
	kind   string
	report models.Report
	// quote is what someone wrote, and is nil when the mail quotes nobody.
	quote *string
	// actor did what the letter is about.
	actor models.UserRef
}

// reader is who gets a letter. It has no name in its address, as a line break in one would lose the mail.
type reader people.Person

func (r reader) MailAddress() mail.Address { return mail.Address{Email: strings.TrimSpace(r.Email)} }

func (r reader) PreferredLocale() string { return r.Locale }

// content is what the view gets. The view makes the address, as here it would start with the host that the browser named.
type content struct {
	Dir        string
	Align      string
	Greeting   string
	Lines      []string
	Button     string
	Route      string
	Report     int64
	LinkHelp   string
	Salutation string
}

func (l letter) Messages(ctx context.Context, _ reader) (notification.Messages, error) {
	words := l.texts.In(lang.Locale(ctx))
	button := words.Get("mail.view_report")
	shown := content{
		Dir:        words.Get("dir"),
		Align:      "left",
		Greeting:   words.Get("mail.greeting"),
		Lines:      l.lines(words),
		Button:     button,
		Route:      links.Name + ".page",
		Report:     l.report.ID,
		LinkHelp:   words.Get("mail.link_help", "action", button),
		Salutation: words.Get("mail.salutation"),
	}
	if shown.Dir == "rtl" {
		shown.Align = "right"
	}
	if l.forDevelopers() {
		shown.Route = links.Name + ".board.page"
	}

	return notification.Messages{Mail: mail.Message{
		Subject: words.Get("mail."+l.kind+"_subject", "title", oneLine(l.report.Title)),
		View:    links.Name + "::mail",
		Data:    shown,
	}}, nil
}

func (l letter) forDevelopers() bool {
	return l.kind == kindNew || l.kind == kindReporterReply || l.kind == kindReopened
}

func (l letter) lines(words texts.Texts) []string {
	lines := []string{words.Get("mail."+l.kind+"_line", "id", strconv.FormatInt(l.report.ID, 10))}
	if l.quote != nil {
		quote := oneLine(*l.quote)
		if quote == "" {
			lines = append(lines, words.Get("mail.reply_images"))
		} else {
			// The marks give the quote the direction of its own first letter, whatever the language of the mail.
			lines = append(lines, "\u2068"+quote+"\u2069")
		}
	}
	if l.kind == kindResolved {
		lines = append(lines, words.Get("mail.resolved_ask"))
	}

	return lines
}

// oneLine also takes out the control characters, with which no mail can be sent.
func oneLine(text string) string {
	return strings.Join(strings.FieldsFunc(text, func(r rune) bool { return unicode.IsSpace(r) || unicode.IsControl(r) }), " ")
}
