package screens

import (
	"context"
	"encoding/json/jsontext"
	"slices"
	"strings"

	"go.laravel.com/config"
	"go.laravel.com/lang"
	"go.laravel.com/urls"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/pin"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

type Reports struct {
	Screen
	Form *Form `json:"form"`
}

type Board struct {
	Screen
	Agents *Agents `json:"agents"`
	// Planning is always on, as an app cannot be without the tables for it.
	Planning bool `json:"planning"`
}

type Screen struct {
	// Title is for the page around the screen.
	Title string `json:"-"`

	Version int            `json:"v"`
	Theme   string         `json:"theme"`
	Dir     string         `json:"dir"`
	Locale  string         `json:"locale"`
	App     App            `json:"app"`
	API     API            `json:"api"`
	URLs    ScreenURLs     `json:"urls"`
	Images  *Files         `json:"images"`
	Editor  *Editor        `json:"editor"`
	Time    jsontext.Value `json:"time"`
	Strings map[string]any `json:"strings"`
}

type App struct {
	Name string `json:"name"`
	URL  string `json:"url"`
}

type API struct {
	URL   string `json:"url"`
	Query string `json:"query"`
}

type ScreenURLs struct {
	Stylesheet string `json:"stylesheet"`
}

type Agents struct {
	Levels []models.Level `json:"levels"`
}

// Reports returns nil for a person without access.
func (d *Documents) Reports(ctx context.Context, person people.Person) (*Reports, error) {
	form, err := d.Form(ctx, &person)
	if err != nil || form == nil {
		return nil, err
	}
	if form.Access != reports.AccessForm {
		form = nil
	}
	screen, err := d.screen(ctx, person, "board.my_reports", d.reportsText)
	if err != nil {
		return nil, err
	}

	return &Reports{Screen: screen, Form: form}, nil
}

// Board returns nil for everyone who is not a developer.
func (d *Documents) Board(ctx context.Context, person people.Person) (*Board, error) {
	if !person.Developer {
		return nil, nil
	}
	screen, err := d.screen(ctx, person, "board.title", d.boardText)
	if err != nil {
		return nil, err
	}

	board := &Board{Screen: screen, Planning: true}
	if len(d.settings.Levels) > 0 {
		board.Agents = &Agents{Levels: d.settings.Levels}
	}

	return board, nil
}

func (d *Documents) screen(ctx context.Context, person people.Person, title string, names []string) (Screen, error) {
	api, err := links.API(ctx, "config")
	if err != nil {
		return Screen{}, err
	}
	query, err := pin.Query(ctx, string(person.Ref.ID))
	if err != nil {
		return Screen{}, err
	}
	locale := lang.Locale(ctx)
	text := d.catalog.In(locale)

	return Screen{
		Title:   text.Get(title),
		Version: documentVersion,
		Theme:   d.theme(ctx),
		Dir:     text.Get("dir"),
		Locale:  texts.Tag(locale),
		App:     App{Name: config.From(ctx).App.Name, URL: strings.TrimSuffix(urls.To(ctx, "/"), "/")},
		API:     API{URL: strings.TrimSuffix(api, "/config"), Query: query},
		URLs:    ScreenURLs{Stylesheet: stylesheet(ctx)},
		Images:  d.images(),
		Editor:  editor(ctx, text),
		Time:    d.times.Table(locale),
		Strings: text.Tree(names),
	}, nil
}

// images is nil for an app that takes no type of image, as a reply takes nothing else.
func (d *Documents) images() *Files {
	policy := d.settings.Files.Images()
	if len(policy.Extensions) == 0 {
		return nil
	}

	return &Files{MaxFiles: policy.MaxFiles, MaxKB: policy.MaxKB, Extensions: policy.Extensions}
}

var sharedText = []string{
	"close", "files", "type", "images", "status", "role", "answer", "composer", "edit", "standalone", "screens",
	"outcomes.edit", "outcomes.save", "outcomes.cancel", "form.title",
	"form.uploading", "form.max_files_reached", "form.file_too_large", "form.file_type_not_allowed", "form.error_session",
}

func reportsText(catalog *texts.Catalog) []string {
	return catalog.Names(append([]string{
		"reports", "item", "form.cancel",
		"board.my_reports", "board.new_report", "board.empty_reports",
	}, sharedText...)...)
}

func boardText(catalog *texts.Catalog) []string {
	names := catalog.Names(append([]string{
		"priority", "activity.someone", "activity.sentence", "kanban", "numbers", "detail", "agents", "outcomes", "board", "plan",
		"item.description", "item.no_description", "destinations.pull_request",
	}, sharedText...)...)

	return slices.DeleteFunc(names, func(name string) bool { return slices.Contains(unusedBoardText, name) })
}

// unusedBoardText is in those groups, but no screen of this package says it.
var unusedBoardText = []string{
	"detail.send_github", "detail.send_github_confirm", "detail.github_queued", "board.context_errors", "outcomes.image_type_unknown",
	"plan.gone", "outcomes.gone",
}
