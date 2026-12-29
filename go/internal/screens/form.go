package screens

import (
	"context"
	"strconv"
	"strings"

	"go.laravel.com/lang"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/pin"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

// Form has no files, no types and no editor for someone who only follows earlier reports.
type Form struct {
	Version int               `json:"v"`
	Access  reports.Access    `json:"access"`
	Theme   string            `json:"theme"`
	Dir     string            `json:"dir"`
	URLs    FormURLs          `json:"urls"`
	Files   *Files            `json:"attachments,omitzero"`
	Types   []FormType        `json:"types,omitzero"`
	Editor  *Editor           `json:"editor,omitzero"`
	Strings map[string]string `json:"strings"`
}

type FormURLs struct {
	Reports    string `json:"reports,omitzero"`
	MyReports  string `json:"my_reports"`
	Stylesheet string `json:"stylesheet"`
}

type FormType struct {
	Value models.Type `json:"value"`
	Label string      `json:"label"`
	Hint  string      `json:"hint"`
	Icon  string      `json:"icon"`
}

type Files struct {
	MaxFiles   int      `json:"max_files"`
	MaxKB      int      `json:"max_kb"`
	Extensions []string `json:"extensions"`
}

var typeIcons = map[models.Type]string{
	models.TypeBug:      "exclamation-triangle",
	models.TypeFeature:  "light-bulb",
	models.TypeQuestion: "question-mark-circle",
	models.TypeOther:    "ellipsis-horizontal-circle",
}

// Form returns nil for a person without access.
func (d *Documents) Form(ctx context.Context, person *people.Person) (*Form, error) {
	access, err := reports.AccessOf(ctx, person)
	if err != nil || access == "" {
		return nil, err
	}
	myReports, err := links.MyReports(ctx)
	if err != nil {
		return nil, err
	}
	text := d.catalog.In(lang.Locale(ctx))
	form := &Form{
		Version: documentVersion,
		Access:  access,
		Theme:   d.theme(ctx),
		Dir:     text.Get("dir"),
		URLs:    FormURLs{MyReports: myReports, Stylesheet: stylesheet(ctx)},
	}
	if access == reports.AccessReports {
		form.Strings = map[string]string{"my_reports": text.Get("board.my_reports")}

		return form, nil
	}

	query, err := pin.Query(ctx, string(person.Ref.ID))
	if err != nil {
		return nil, err
	}
	if form.URLs.Reports, err = links.Pinned(ctx, query, "reports.store"); err != nil {
		return nil, err
	}
	form.Files = &Files{
		MaxFiles:   d.settings.Files.MaxFiles,
		MaxKB:      d.settings.Files.MaxKB,
		Extensions: d.settings.Files.Extensions,
	}
	form.Types = formTypes(text)
	form.Editor = editor(ctx, text)
	form.Strings = d.formText(text)

	return form, nil
}

func formTypes(text texts.Texts) []FormType {
	types := make([]FormType, 0, len(models.Types))
	for _, kind := range models.Types {
		types = append(types, FormType{
			Value: kind,
			Label: text.Get("type." + string(kind)),
			Hint:  text.Get("type_hint." + string(kind)),
			Icon:  typeIcons[kind],
		})
	}

	return types
}

// plainFormText keeps its placeholders, which the form fills.
var plainFormText = []string{
	"heading", "intro", "type", "title", "title_placeholder", "description", "description_placeholder",
	"attachments", "drop", "browse", "submit", "cancel", "view_reports", "sent_title", "sent_ref",
	"sent_body", "follow", "send_another", "remove_file", "sending", "error_session", "error_rate_limited",
	"error_generic", "uploading_files", "attachments_failed_named", "file_type_not_allowed",
}

func (d *Documents) formText(text texts.Texts) map[string]string {
	size := d.settings.Files.Megabytes()
	count := strconv.Itoa(d.settings.Files.MaxFiles)
	types := strings.ToUpper(strings.Join(d.settings.Files.Extensions, ", "))

	form := map[string]string{
		"launcher":     text.Get("launcher"),
		"close":        text.Get("close"),
		"context_note": text.Get("form.context"),
		"load_failed":  text.Get("screens.load_failed"),
		"attachments_hint": strings.Join([]string{
			text.Get("form.paste_hint"),
			text.Get("form.attachments_hint", "types", types, "size", size),
			text.Get("form.max_files", "count", count),
		}, " · "),
		"max_files_reached": text.Get("form.max_files_reached", "count", count),
		"file_too_large":    text.Get("form.file_too_large", "size", size),
		"size_kb":           text.Get("files.kb"),
		"size_mb":           text.Get("files.mb"),
	}
	for _, name := range plainFormText {
		form[name] = text.Get("form." + name)
	}

	return form
}

func stylesheet(ctx context.Context) string {
	return links.Asset(ctx, "feedback-board.css")
}
