package handlers

import (
	"context"
	"net/http"
	"unicode/utf8"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/str"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/once"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/pagecontext"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/pin"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

type Reports struct {
	Project  string
	MaxFiles int
	Context  pagecontext.Collector
	Once     once.Guard
}

const (
	maxTitleLength = 255
	maxTextLength  = 16000
)

type newReport struct {
	Type        models.Type   `json:"type"`
	Title       string        `json:"title"`
	Description *string       `json:"description"`
	Format      models.Format `json:"format"`
	// Page is a hint that is never refused, whatever it holds.
	Page any `json:"page"`
}

func (newReport) Authorize(r *web.Request) error {
	return auth.Allow(people.From(r).MayReport)
}

func (f *newReport) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Type, rule.Required, rule.In(models.Types...)),
		rule.Field(&f.Title, rule.Required, api.Text, rule.Max(maxTitleLength)),
		rule.Field(&f.Description, api.Text, rule.Max(maxTextLength)),
		rule.Field(&f.Format, rule.In(models.Formats...)),
	)
}

type createdReport struct {
	ID          int64      `json:"id"`
	URL         string     `json:"url"`
	Attachments fileUpload `json:"attachments"`
}

type fileUpload struct {
	URL       string   `json:"url"`
	MaxFiles  int      `json:"max_files"`
	OpenUntil api.Time `json:"open_until"`
}

func (h Reports) Store(r *web.Request) *web.Response {
	form, err := r.Validate[newReport]()
	if err != nil {
		return web.Fail(err)
	}
	draft := reports.Draft{
		Type:        form.Type,
		Title:       form.Title,
		Description: form.Description,
		Format:      form.Format,
		Meta:        h.meta(r, form.Page),
	}
	report, err := h.Once.Create(r, "report", func(ctx context.Context, remember once.Remember) (*models.Report, error) {
		return db.TransactionValue(ctx, func(ctx context.Context) (*models.Report, error) {
			report, err := reports.Create(ctx, h.Project, people.From(r), draft)
			if err != nil {
				return nil, err
			}

			return report, remember(ctx, report.ID)
		})
	})
	if err != nil {
		return web.Fail(err)
	}
	created, err := h.created(r, *report)
	if err != nil {
		return web.Fail(err)
	}

	return api.Answer(created).WithStatus(http.StatusCreated)
}

func (h Reports) created(r *web.Request, report models.Report) (createdReport, error) {
	page, err := links.Report(r, report.ID)
	if err != nil {
		return createdReport{}, err
	}
	query, err := pin.Carry(r, string(report.Reporter.ID))
	if err != nil {
		return createdReport{}, err
	}
	upload, err := links.Pinned(r, query, "reports.attachments.store", "report", report.ID)
	if err != nil {
		return createdReport{}, err
	}

	return createdReport{
		ID:  report.ID,
		URL: page,
		Attachments: fileUpload{
			URL:       upload,
			MaxFiles:  h.MaxFiles,
			OpenUntil: api.Time(reports.FilesUntil(report.CreatedAt, report.EditedAt)),
		},
	}, nil
}

const (
	maxAddressLength = 2048
	maxBrowserLength = 2048
)

func (h Reports) meta(r *web.Request, page any) models.Meta {
	// The page says its address, as a browser may send no Referer header, or only a part of it.
	address := addressOf(textAt(page, "url"))
	if address == "" {
		address = addressOf(r.Referer())
	}

	return models.Meta{
		URL:       address,
		UserAgent: str.Take(api.Clean(r.UserAgent()), maxBrowserLength),
		Locale:    lang.Locale(r),
		Context:   h.Context.Collect(r, address, textAt(page, "inertia", "component")),
	}
}

// addressOf is empty for an address that is too long, as a part of one leads elsewhere.
func addressOf(text string) string {
	address := api.Clean(text)
	if utf8.RuneCountInString(address) > maxAddressLength {
		return ""
	}

	return address
}

func textAt(input any, keys ...string) string {
	for _, key := range keys {
		object, _ := input.(map[string]any)
		input = object[key]
	}
	text, _ := input.(string)

	return text
}
