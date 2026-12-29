package notifications

import (
	"context"
	"strconv"
	"strings"
	"unicode"

	"go.laravel.com/config"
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
	Kind       string
	Name       string
	Greeting   string
	Line       string
	Report     card
	Quote      []string
	After      []string
	Button     string
	Route      string
	LinkHelp   string
	Salutation string
}

type card struct {
	ID          int64
	Title       string
	Description string
	Type        string
	TypeLabel   string
	Status      string
	StatusLabel string
	// Reporter is only for the developers.
	Reporter string
}

func (l letter) Messages(ctx context.Context, to reader) (notification.Messages, error) {
	words := l.texts.In(lang.Locale(ctx))
	name, reporter := oneLine(people.Person(to).Label()), l.reporter()
	about := card{
		ID:          l.report.ID,
		Title:       oneLine(l.report.Title),
		Type:        string(l.report.Type),
		TypeLabel:   words.Get("type." + string(l.report.Type)),
		Status:      string(l.report.Status),
		StatusLabel: words.Get("status." + string(l.report.Status)),
	}
	if l.report.Description != nil {
		about.Description = l.report.Format().Plain(*l.report.Description)
	}
	// Any text of a mail can use them.
	values := []string{
		"id", strconv.FormatInt(about.ID, 10), "title", about.Title, "type", about.TypeLabel, "status", about.StatusLabel,
		"reporter", reporter, "name", name, "app", config.From(ctx).App.Name,
	}
	text := func(name string) string { return words.Get("mail."+name, values...) }

	button := text("view_report")
	shown := content{
		Dir:        words.Get("dir"),
		Align:      "left",
		Kind:       l.kind,
		Name:       name,
		Greeting:   text("greeting"),
		Line:       text(l.kind + "_line"),
		Report:     about,
		Quote:      l.quoted(),
		Button:     button,
		Route:      links.Name + ".page",
		LinkHelp:   words.Get("mail.link_help", append(values, "action", button)...),
		Salutation: text("salutation"),
	}
	if shown.Dir == "rtl" {
		shown.Align = "right"
	}
	if l.forDevelopers() {
		shown.Route, shown.Report.Reporter = links.Name+".board.page", reporter
	}
	if l.quote != nil && shown.Quote == nil {
		shown.After = append(shown.After, text("reply_images"))
	}
	if l.kind == kindResolved {
		shown.After = append(shown.After, text("resolved_ask"))
	}

	return notification.Messages{Mail: mail.Message{Subject: text(l.kind + "_subject"), View: links.Name + "::mail", Data: shown}}, nil
}

func (l letter) forDevelopers() bool {
	return l.kind == kindNew || l.kind == kindReporterReply || l.kind == kindReopened
}

func (l letter) reporter() string {
	for _, label := range []*string{l.report.ReporterName, l.report.ReporterEmail} {
		if label != nil && oneLine(*label) != "" {
			return oneLine(*label)
		}
	}

	return ""
}

// quoted is nil when someone sent only images, too.
func (l letter) quoted() []string {
	if l.quote == nil {
		return nil
	}
	var lines []string
	for line := range strings.Lines(strings.TrimSpace(*l.quote)) {
		lines = append(lines, oneLine(line))
	}

	return lines
}

// oneLine also takes out the control characters, with which no mail can be sent.
func oneLine(text string) string {
	return strings.Join(strings.FieldsFunc(text, func(r rune) bool { return unicode.IsSpace(r) || unicode.IsControl(r) }), " ")
}
