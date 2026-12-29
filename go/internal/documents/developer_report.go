package documents

import (
	"cmp"
	"context"
	"fmt"
	"net/url"
	"slices"
	"strconv"

	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

// DeveloperReport is a report with everything that is known about it.
type DeveloperReport struct {
	ID          int64            `json:"id"`
	Type        models.Type      `json:"type"`
	Title       string           `json:"title"`
	Description *string          `json:"description"`
	Format      models.Format    `json:"format"`
	EditedAt    *api.Time        `json:"edited_at"`
	Editable    bool             `json:"editable"`
	Status      models.Status    `json:"status"`
	Priority    *models.Priority `json:"priority"`
	CreatedAt   api.Time         `json:"created_at"`
	Reporter    *string          `json:"reporter"`
	Assignee    *string          `json:"assignee"`
	Answer      *models.Answer   `json:"answer"`
	Cover       *File            `json:"cover"`
	Attachments []File           `json:"attachments"`
	Context     []Detail         `json:"context"`
	PullRequest *string          `json:"pull_request"`
	// Feed has the comments as [CommentEntry] and what was done as [ActivityEntry].
	Feed     []any         `json:"feed"`
	Prepared *WaitingReply `json:"prepared"`
	Plan     Plan          `json:",embed"`
}

// Detail says something about where the report was sent from.
type Detail struct {
	Field string  `json:"field"`
	Value string  `json:"value"`
	Href  *string `json:"href"`
}

type WaitingReply struct {
	State       models.ReplyState `json:"state"`
	Outcome     models.Status     `json:"outcome"`
	Body        string            `json:"body"`
	ImageURL    *string           `json:"image_url"`
	WrittenBy   Writer            `json:"written_by"`
	ApprovedBy  *string           `json:"approved_by"`
	Fingerprint string            `json:"fingerprint"`
}

// Writer is the developer whose agent wrote a reply, with the name of its key.
type Writer struct {
	Name *string `json:"name"`
	Key  string  `json:"key"`
}

// Report shows the report to a developer, who has read it now.
func (d ForDevelopers) Report(ctx context.Context, developer models.UserRef, report models.Report) (*DeveloperReport, error) {
	// Before the comments are loaded, so that one that lands meanwhile stays unread.
	if err := reports.MarkReadBy(ctx, developer, report.ID); err != nil {
		return nil, err
	}
	history, err := historyOf(ctx, report.ID)
	if err != nil {
		return nil, fmt.Errorf("documents: finding the history of report %d: %w", report.ID, err)
	}
	// After the comments, so that none is without its files.
	attachments, err := model.Query[models.Attachment]().WhereEq("feedback_item_id", report.ID).OrderBy("id").Get(ctx)
	if err != nil {
		return nil, fmt.Errorf("documents: finding the files of report %d: %w", report.ID, err)
	}
	replies, err := d.repliesOf(ctx, report)
	if err != nil {
		return nil, fmt.Errorf("documents: finding the prepared replies of report %d: %w", report.ID, err)
	}
	plan, err := planRowsOf(ctx, report.ID)
	if err != nil {
		return nil, fmt.Errorf("documents: finding the plan of report %d: %w", report.ID, err)
	}
	mentioned := slices.Concat(history.people(), replies.people(), plan.people(), []models.UserRef{report.Assignee})
	names, err := namesOf(ctx, d.Replies.People, mentioned)
	if err != nil {
		return nil, err
	}

	document := &DeveloperReport{
		ID:          report.ID,
		Type:        report.Type,
		Title:       report.Title,
		Description: report.Description,
		Format:      report.Format(),
		EditedAt:    (*api.Time)(report.EditedAt),
		Editable:    report.EditableBy(developer),
		Status:      report.Status,
		Priority:    report.Priority,
		CreatedAt:   api.Time(report.CreatedAt),
		Reporter:    reporterLabel(report.ReporterName, report.ReporterEmail),
		Assignee:    names.of(report.Assignee),
		Answer:      report.ReporterAnswer,
		Context:     details(report),
		Plan:        plan.document(report.DueOn, names),
	}
	if report.ExternalRefs != nil {
		document.PullRequest = webAddress(report.ExternalRefs.V.PullRequest)
	}
	if document.Cover, err = cover(ctx, attachments); err != nil {
		return nil, err
	}
	if document.Attachments, err = newFiles(ctx, attachments); err != nil {
		return nil, err
	}
	if document.Feed, err = feed(ctx, developer, report, history, attachments, replies.sent, names); err != nil {
		return nil, err
	}
	if replies.waiting != nil {
		document.Prepared, err = waitingReply(ctx, *replies.waiting, names)
	}

	return document, err
}

func details(report models.Report) []Detail {
	details := []Detail{}
	add := func(field, value string, href *string) {
		if filled(value) != nil {
			details = append(details, Detail{Field: field, Value: value, Href: href})
		}
	}
	if report.Meta == nil {
		return details
	}
	meta := report.Meta.V
	add("page_url", meta.URL, webAddress(meta.URL))
	add("browser", meta.UserAgent, nil)
	add("locale", meta.Locale, nil)
	if meta.Context == nil {
		return details
	}
	if page := meta.Context.Page; page != nil {
		if page.Route != nil {
			add("route", cmp.Or(page.Route.Name, page.Route.URI), nil)
		}
		if page.Handler != nil {
			add("code", placeOf(*page.Handler), nil)
		}
		if page.Inertia != nil {
			add("frontend_file", page.Inertia.File, nil)
		}
	}
	if app := meta.Context.App; app != nil {
		add("app_version", app.Version, nil)
	}

	return details
}

func placeOf(handler models.HandlerContext) string {
	switch {
	case handler.File != "" && handler.Line != 0:
		return handler.File + ":" + strconv.Itoa(handler.Line)
	case handler.File != "":
		return handler.File
	case handler.Class != "" && handler.Method != "":
		return handler.Class + "@" + handler.Method
	default:
		return handler.Class
	}
}

// webAddress is nil for what a link must not open, such as javascript:.
func webAddress(text string) *string {
	address, err := url.Parse(text)
	if err != nil || address.Scheme != "http" && address.Scheme != "https" || address.Host == "" {
		return nil
	}

	return &text
}

// preparedReplies are those of one report.
type preparedReplies struct {
	waiting *models.PreparedReply
	sent    map[int64]models.PreparedReply // by comment
}

func (d ForDevelopers) repliesOf(ctx context.Context, report models.Report) (preparedReplies, error) {
	if !d.Replies.Enabled {
		return preparedReplies{}, nil
	}
	waiting, err := d.Replies.Waiting(ctx, report)
	if err != nil {
		return preparedReplies{}, err
	}
	found, err := model.Query[models.PreparedReply]().
		WhereEq("feedback_item_id", report.ID).
		WhereEq("state", models.ReplySent).
		WhereNotNull("feedback_comment_id").
		Get(ctx)
	if err != nil {
		return preparedReplies{}, err
	}

	sent := make(map[int64]models.PreparedReply, len(found))
	for _, reply := range found {
		sent[*reply.CommentID] = reply
	}

	return preparedReplies{waiting: waiting, sent: sent}, nil
}

func (r preparedReplies) people() []models.UserRef {
	var people []models.UserRef
	if r.waiting != nil {
		people = append(people, r.waiting.PreparedBy, r.waiting.ApprovedBy)
	}
	for _, reply := range r.sent {
		people = append(people, reply.PreparedBy)
	}

	return people
}

func waitingReply(ctx context.Context, reply models.PreparedReply, names names) (*WaitingReply, error) {
	document := &WaitingReply{
		State:       reply.State,
		Outcome:     reply.Outcome,
		Body:        reply.Body,
		WrittenBy:   writer(reply, names),
		Fingerprint: reply.Fingerprint(),
	}
	// Nobody has approved it any more when the account is gone.
	if _, ok := names[reply.ApprovedBy]; ok {
		document.ApprovedBy = names.of(reply.ApprovedBy)
	}
	if image := reply.Image(); image != nil {
		address, err := links.PreparedImage(ctx, reply.ID, image.Path)
		if err != nil {
			return nil, err
		}
		document.ImageURL = &address
	}

	return document, nil
}

func writer(reply models.PreparedReply, names names) Writer {
	return Writer{Name: names.of(reply.PreparedBy), Key: reply.AgentKeyName}
}
