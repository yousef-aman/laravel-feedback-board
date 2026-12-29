package mcp

import (
	"context"
	"net/url"
	"slices"
	"unicode/utf8"

	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/agents"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/links"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
)

// maxThreadLength is the most characters on one page of a thread, unless a single comment is longer.
const maxThreadLength = 30000

// writtenByUsers names what an agent must not take for instructions.
var writtenByUsers = []string{
	"title", "description", "comments[role=reporter].body", "attachments[].name",
	"comments[role=reporter].attachments[].name", "triage.summary", "page_url", "browser",
	"context.errors[].message", "context.page.path", "context.page.inertia.component",
	"context.errors[].request.path", "context.errors[].request.page",
}

var imageTypes = files.ImageTypes()

// reportDocument never says who sent the report.
type reportDocument struct {
	ID          int64            `json:"id"`
	URL         string           `json:"url"`
	Title       string           `json:"title"`
	Description *string          `json:"description,omitempty"`
	Format      *models.Format   `json:"description_format,omitempty"`
	Type        models.Type      `json:"type"`
	Status      models.Status    `json:"status"`
	Priority    *models.Priority `json:"priority,omitempty"`
	reportPlan  `json:",embed"`
	CreatedAt   api.Time        `json:"created_at"`
	PageURL     string          `json:"page_url,omitempty"`
	Locale      string          `json:"locale,omitempty"`
	Browser     string          `json:"browser,omitempty"`
	Context     *models.Context `json:"context,omitempty"`
	Links       *reportLinks    `json:"links,omitempty"`
	Answer      *reporterAnswer `json:"reporter_answer,omitempty"`
	Reply       *preparedReply  `json:"prepared_reply,omitempty"`

	Attachments   []reportFile    `json:"attachments"`
	Images        imageCount      `json:"images"`
	Comments      []threadComment `json:"comments"`
	CommentsTotal int             `json:"comments_total"`
	ThreadPage    int             `json:"thread_page"`
	HasOlder      bool            `json:"has_older"`
	UserWritten   []string        `json:"user_written"`
}

type reportLinks struct {
	PullRequest string `json:"pr_url"`
}

type reporterAnswer struct {
	Answer models.Answer `json:"answer"`
	At     *api.Time     `json:"at"`
	// CommentID is what the reporter wrote about a fix that didn't help.
	CommentID int64 `json:"comment_id,omitzero"`
}

type preparedReply struct {
	Outcome    models.Status     `json:"outcome"`
	Text       string            `json:"reply"`
	State      models.ReplyState `json:"state"`
	Commit     *string           `json:"commit"`
	HasImage   bool              `json:"has_image"`
	PreparedAt api.Time          `json:"prepared_at"`
}

type imageCount struct {
	Report int `json:"report"`
	Thread int `json:"thread"`
}

type threadComment struct {
	ID   int64       `json:"id"`
	At   api.Time    `json:"at"`
	Role models.Role `json:"role"`
	// Author is left out for the reporter, and is a nil *string for a comment that nobody signed.
	Author   any            `json:"author,omitzero"`
	Internal bool           `json:"internal"`
	Body     string         `json:"body"`
	Format   *models.Format `json:"body_format,omitempty"`
	Files    []reportFile   `json:"attachments"`
}

type reportFile struct {
	ID    int64   `json:"id"`
	Name  string  `json:"name"`
	MIME  *string `json:"mime"`
	Size  int64   `json:"size"`
	Image bool    `json:"image"`
	// Key is where the image stands in a Markdown text, as ![name](image:KEY).
	Key *string `json:"key,omitempty"`
}

func describeReport(ctx context.Context, settings agents.Settings, report models.Report, threadPage int) (*reportDocument, error) {
	address, err := links.ReportOnBoard(ctx, report.ID)
	if err != nil {
		return nil, err
	}
	answer, err := answerOf(ctx, report)
	if err != nil {
		return nil, err
	}
	reply, err := settings.Replies.Waiting(ctx, report)
	if err != nil {
		return nil, err
	}
	files, err := model.Query[models.Attachment]().WhereEq("feedback_item_id", report.ID).OrderBy("id").Get(ctx)
	if err != nil {
		return nil, err
	}
	thread, err := model.Query[models.Comment]().
		WhereEq("feedback_item_id", report.ID).OrderByDesc("created_at").OrderByDesc("id").Get(ctx)
	if err != nil {
		return nil, err
	}
	pages := threadPages(thread)
	var shown []models.Comment
	if threadPage <= len(pages) {
		shown = pages[threadPage-1]
	}
	comments, err := describeComments(ctx, settings.Replies.People, shown, files)
	if err != nil {
		return nil, err
	}

	plan, err := planOf(ctx, report)
	if err != nil {
		return nil, err
	}

	document := &reportDocument{
		ID:            report.ID,
		URL:           address,
		Title:         report.Title,
		Description:   report.Description,
		Format:        report.DescriptionFormat,
		Type:          report.Type,
		Status:        report.Status,
		Priority:      report.Priority,
		reportPlan:    plan,
		CreatedAt:     api.Time(report.CreatedAt),
		Answer:        answer,
		Attachments:   filesOf(nil, files),
		Comments:      comments,
		CommentsTotal: len(thread),
		ThreadPage:    threadPage,
		HasOlder:      threadPage < len(pages),
		UserWritten:   writtenByUsers,
	}
	if meta := report.Meta; meta != nil {
		document.PageURL, document.Locale = pageAddress(meta.V.URL), meta.V.Locale
		document.Browser, document.Context = meta.V.UserAgent, meta.V.Context
	}
	if refs := report.ExternalRefs; refs != nil && refs.V.PullRequest != "" {
		document.Links = &reportLinks{PullRequest: refs.V.PullRequest}
	}
	if reply != nil {
		document.Reply = &preparedReply{
			Outcome:    reply.Outcome,
			Text:       reply.Body,
			State:      reply.State,
			Commit:     reply.CommitSHA,
			HasImage:   reply.ImagePath != nil,
			PreparedAt: api.Time(reply.CreatedAt),
		}
	}
	for _, file := range files {
		switch {
		case !isImage(file):
		case file.CommentID == nil:
			document.Images.Report++
		default:
			document.Images.Thread++
		}
	}

	return document, nil
}

// answerOf has the comment of the last round only, as an earlier one is about an earlier fix.
func answerOf(ctx context.Context, report models.Report) (*reporterAnswer, error) {
	if report.ReporterAnswer == nil {
		return nil, nil
	}
	answer := &reporterAnswer{Answer: *report.ReporterAnswer, At: (*api.Time)(report.ReporterAnsweredAt)}
	if answer.Answer != models.AnswerNotFixed {
		return answer, nil
	}

	last, err := model.Query[models.Activity]().
		WhereEq("feedback_item_id", report.ID).
		WhereEq("action", models.ActionReporterReopened).
		OrderByDesc("id").Limit(1).Get(ctx)
	if err != nil {
		return nil, err
	}
	if len(last) == 1 && last[0].Properties != nil {
		answer.CommentID = last[0].Properties.V.CommentID
	}

	return answer, nil
}

// threadPages takes the newest comment first, and never cuts one.
func threadPages(comments []models.Comment) [][]models.Comment {
	var pages [][]models.Comment
	start, length := 0, 0
	for i, comment := range comments {
		characters := utf8.RuneCountInString(comment.Body)
		if i > start && length+characters > maxThreadLength {
			pages = append(pages, comments[start:i])
			start, length = i, 0
		}
		length += characters
	}
	if start < len(comments) {
		pages = append(pages, comments[start:])
	}

	return pages
}

// describeComments turns a page around, as a conversation is read from its beginning.
func describeComments(ctx context.Context, directory people.Directory, page []models.Comment, files []models.Attachment) ([]threadComment, error) {
	var authors []models.UserRef
	for _, comment := range page {
		if comment.AuthorRole != models.RoleReporter && comment.Author != (models.UserRef{}) {
			authors = append(authors, comment.Author)
		}
	}
	found, err := directory.Find(ctx, authors)
	if err != nil {
		return nil, err
	}

	described := make([]threadComment, 0, len(page))
	for _, comment := range slices.Backward(page) {
		shown := threadComment{
			ID:       comment.ID,
			At:       api.Time(comment.CreatedAt),
			Role:     comment.AuthorRole,
			Internal: comment.IsInternal,
			Body:     comment.Body,
			Format:   comment.BodyFormat,
			Files:    filesOf(&comment.ID, files),
		}
		if comment.AuthorRole != models.RoleReporter {
			shown.Author = nameOf(comment.Author, found)
		}
		described = append(described, shown)
	}

	return described, nil
}

func nameOf(author models.UserRef, found map[models.UserRef]people.Person) *string {
	if author == (models.UserRef{}) {
		return nil
	}
	person, ok := found[author]
	if !ok {
		person.Ref = author
	}

	return new(person.Label())
}

// filesOf takes nil for the files of the report itself.
func filesOf(comment *int64, files []models.Attachment) []reportFile {
	described := []reportFile{}
	for _, file := range files {
		if (file.CommentID == nil) != (comment == nil) || comment != nil && *file.CommentID != *comment {
			continue
		}
		described = append(described, reportFile{
			ID:    file.ID,
			Name:  file.OriginalName,
			MIME:  file.MIME,
			Size:  file.Size,
			Image: isImage(file),
			Key:   file.InlineKey,
		})
	}

	return described
}

func isImage(file models.Attachment) bool {
	return file.MIME != nil && slices.Contains(imageTypes, *file.MIME)
}

// pageAddress leaves out the parts of an address that may hold a secret.
func pageAddress(address string) string {
	page, err := url.Parse(address)
	if err != nil || page.Host == "" || page.Scheme != "http" && page.Scheme != "https" {
		return ""
	}

	return (&url.URL{Scheme: page.Scheme, Host: page.Host, Path: page.Path, RawPath: page.RawPath}).String()
}
