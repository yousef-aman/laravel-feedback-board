package contract

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"path"
	"strconv"
	"strings"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

const (
	disk      = "local"
	directory = "feedback-board"

	// repliesFrom starts the ids of the history entries of comments, which the scenario leaves out.
	repliesFrom = 1000
)

// writer inserts the rows as they stand, past every rule of the board.
type writer struct {
	t      testing.TB
	ctx    context.Context
	client *laraveltest.Client
	people map[string]*testapp.User
	keys   map[int64]models.AgentKey
}

func insert(t testing.TB, client *laraveltest.Client, scenario data) map[string]*testapp.User {
	t.Helper()
	w := writer{t: t, ctx: client.Context(), client: client, people: map[string]*testapp.User{}, keys: map[int64]models.AgentKey{}}
	each(w, scenario.People, w.person)
	each(w, scenario.Reports, w.report)
	each(w, scenario.Comments, w.comment)
	each(w, scenario.Attachments, w.attachment)
	each(w, scenario.Activities, w.activity)
	each(w, scenario.Labels, w.label)
	each(w, scenario.Members, w.member)
	each(w, scenario.Checklists, w.checklist)
	each(w, scenario.AgentKeys, w.agentKey)
	each(w, scenario.PreparedReplies, w.preparedReply)
	each(w, scenario.Reads, w.read)
	w.check(w.continueIDs())

	return w.people
}

func each[T any](w writer, rows []T, store func(row T) error) {
	w.t.Helper()
	for _, row := range rows {
		w.check(store(row))
	}
}

func (w writer) check(err error) {
	w.t.Helper()
	if err != nil {
		w.t.Fatalf("inserting the scenario: %v", err)
	}
}

func (w writer) person(row personRow) error {
	user := &testapp.User{Name: row.Name, Email: row.Email, IsDeveloper: row.Developer}
	w.people[row.Key] = user

	return model.Create(w.ctx, user)
}

func (w writer) report(row reportRow) error {
	report := &models.Report{
		ID:                 row.ID,
		Project:            "default",
		Reporter:           w.ref(row.Reporter),
		Title:              row.Title,
		Description:        row.Description,
		DescriptionFormat:  (*models.Format)(row.Format),
		EditedAt:           row.EditedAt,
		DueOn:              row.DueOn,
		Type:               models.Type(row.Type),
		Status:             models.Status(row.Status),
		Priority:           (*models.Priority)(row.Priority),
		Assignee:           w.ref(row.Assignee),
		Meta:               new(db.NewJSON(meta(row))),
		ResolvedAt:         row.ResolvedAt,
		ReporterReadAt:     row.ReadAt,
		ReporterActivityAt: &row.ActivityAt,
		ReporterAnswer:     (*models.Answer)(row.Answer),
		ReporterAnsweredAt: row.AnsweredAt,
		CreatedAt:          row.CreatedAt,
		UpdatedAt:          row.ActivityAt,
	}
	if reporter, ok := w.people[row.Reporter]; ok {
		report.ReporterName, report.ReporterEmail = &reporter.Name, &reporter.Email
	}
	if row.PullRequest != "" {
		report.ExternalRefs = new(db.NewJSON(models.ExternalRefs{PullRequest: row.PullRequest}))
	}

	return model.Create(w.ctx, report)
}

func meta(row reportRow) models.Meta {
	from := row.Context
	var page models.PageContext
	if from.Route != "" {
		page.Route = &models.RouteContext{Name: from.Route}
	}
	if file, line, ok := strings.Cut(from.Code, ":"); ok {
		number, _ := strconv.Atoi(line)
		page.Handler = &models.HandlerContext{Kind: "controller", File: file, Line: number}
	}
	if file := from.FrontendFile; file != "" {
		component := strings.TrimSuffix(path.Base(file), path.Ext(file))
		page.Inertia = &models.InertiaContext{Component: component, File: file}
	}

	stored := models.Meta{URL: from.PageURL, UserAgent: from.Browser, Locale: from.Locale}
	technical := models.Context{Version: models.ContextVersion}
	if page != (models.PageContext{}) {
		technical.Page = &page
	}
	if from.AppVersion != "" {
		technical.App = &models.AppContext{Version: from.AppVersion}
	}
	if technical.Page != nil || technical.App != nil {
		stored.Context = &technical
	}

	return stored
}

func (w writer) comment(row commentRow) error {
	author := w.ref(row.Author)
	err := model.Create(w.ctx, &models.Comment{
		ID:         row.ID,
		ReportID:   row.Report,
		Author:     author,
		AuthorRole: models.Role(row.Role),
		Body:       row.Body,
		BodyFormat: (*models.Format)(row.Format),
		EditedAt:   row.EditedAt,
		IsInternal: row.Internal,
		CreatedAt:  row.CreatedAt,
		UpdatedAt:  row.CreatedAt,
	})
	if err != nil {
		return err
	}

	return model.Create(w.ctx, &models.Activity{
		ID:         repliesFrom + row.ID,
		ReportID:   row.Report,
		Actor:      author,
		Action:     models.ActionReplied,
		Properties: new(db.NewJSON(models.ActivityProperties{IsInternal: row.Internal})),
		CreatedAt:  row.CreatedAt,
	})
}

func (w writer) attachment(row attachmentRow) error {
	file, err := w.file(row.Report, fmt.Sprintf("attachment-%d", row.ID), row.Name)
	if err != nil {
		return err
	}

	return model.Create(w.ctx, &models.Attachment{
		ID:           row.ID,
		ReportID:     row.Report,
		CommentID:    row.Comment,
		Disk:         disk,
		Path:         file,
		OriginalName: row.Name,
		MIME:         &row.MIME,
		Size:         row.Size,
		InlineKey:    row.InlineKey,
		CreatedAt:    row.CreatedAt,
		UpdatedAt:    row.CreatedAt,
	})
}

func (w writer) activity(row activityRow) error {
	activity := &models.Activity{
		ID:        row.ID,
		ReportID:  row.Report,
		Actor:     w.ref(row.Actor),
		Action:    models.Action(row.Action),
		CreatedAt: row.CreatedAt,
	}
	switch row.Action {
	case "created", "status_changed":
		activity.FromStatus, activity.ToStatus = (*models.Status)(row.From), (*models.Status)(row.To)
	case "assigned", "unassigned":
		activity.Action = models.ActionAssigned
		activity.Properties = new(db.NewJSON(models.ActivityProperties{Assignee: new(models.Assignee(w.ref(row.Assignee)))}))
	case "member_added", "member_removed":
		activity.Properties = new(db.NewJSON(models.ActivityProperties{Assignee: new(models.Assignee(w.ref(row.Member)))}))
	case "priority_changed", "type_changed", "due_changed":
		activity.Properties = new(db.NewJSON(models.ActivityProperties{From: value(row.From), To: value(row.To)}))
	case "reporter_reopened":
		activity.Properties = new(db.NewJSON(models.ActivityProperties{CommentID: row.Comment}))
	}

	return model.Create(w.ctx, activity)
}

func (w writer) label(row labelRow) error {
	label := models.Label{ID: row.ID, Name: row.Name, Color: models.Color(row.Color)}
	if err := model.Create(w.ctx, &label); err != nil {
		return err
	}
	for _, id := range row.Reports {
		if err := model.AttachTo(w.ctx, &models.Report{ID: id}, "labels", row.ID); err != nil {
			return err
		}
	}

	return nil
}

func (w writer) member(row memberRow) error {
	return model.Create(w.ctx, &models.Member{ReportID: row.Report, User: w.ref(row.Person)})
}

func (w writer) checklist(row checklistRow) error {
	if err := model.Create(w.ctx, &models.Checklist{ID: row.ID, ReportID: row.Report, Title: row.Title}); err != nil {
		return err
	}
	for i, one := range row.Tasks {
		task := models.Task{ID: one.ID, ChecklistID: row.ID, Text: one.Text, Done: one.Done, Position: int64(i + 1)}
		if err := model.Create(w.ctx, &task); err != nil {
			return err
		}
	}

	return nil
}

func (w writer) agentKey(row agentKeyRow) error {
	hash := sha256.Sum256(fmt.Appendf(nil, "contract key %d", row.ID))
	key := models.AgentKey{
		ID:         row.ID,
		Owner:      w.ref(row.Owner),
		Name:       row.Name,
		KeyHash:    hex.EncodeToString(hash[:]),
		Level:      models.Level(row.Level),
		LastUsedAt: row.LastUsedAt,
		CreatedAt:  row.CreatedAt,
		UpdatedAt:  row.CreatedAt,
	}
	if row.LastUsedAt != nil {
		key.UpdatedAt = *row.LastUsedAt
	}
	w.keys[row.ID] = key

	return model.Create(w.ctx, &key)
}

func (w writer) preparedReply(row preparedReplyRow) error {
	key := w.keys[row.Key]
	reply := &models.PreparedReply{
		ID:           row.ID,
		ReportID:     row.Report,
		Outcome:      models.Status(row.Outcome),
		Body:         row.Body,
		State:        models.ReplyState(row.State),
		AgentKeyID:   &key.ID,
		AgentKeyName: key.Name,
		PreparedBy:   key.Owner,
		ApprovedBy:   w.ref(row.ApprovedBy),
		ApprovedAt:   row.ApprovedAt,
		SentAt:       row.SentAt,
		CommentID:    row.Comment,
		CreatedAt:    row.CreatedAt,
		UpdatedAt:    row.CreatedAt,
	}
	if row.ApprovedAt != nil {
		reply.ApprovedVia, reply.UpdatedAt = new(models.ViaBoard), *row.ApprovedAt
	}
	if row.SentAt != nil {
		reply.SentVia = new(models.ViaBoard)
	}
	if image := row.Image; image != nil {
		file, err := w.file(row.Report, fmt.Sprintf("prepared-%d", row.ID), image.Name)
		if err != nil {
			return err
		}
		reply.ImageDisk, reply.ImagePath = new(disk), &file
		reply.ImageName, reply.ImageMIME, reply.ImageSize = &image.Name, &image.MIME, &image.Size
	}

	return model.Create(w.ctx, reply)
}

func (w writer) read(row readRow) error {
	return model.Create(w.ctx, &models.Read{ReportID: row.Report, Reader: w.ref(row.Reader), ReadAt: row.ReadAt})
}

func (w writer) file(report int64, name, original string) (string, error) {
	file := path.Join(directory, strconv.FormatInt(report, 10), name+path.Ext(original))

	return file, w.client.Disk(disk).Put(w.ctx, file, []byte(name))
}

// ref is empty for a report or a line that has no person.
func (w writer) ref(person string) models.UserRef {
	user, ok := w.people[person]
	if !ok {
		return models.UserRef{}
	}

	return models.UserRef{Type: "user", ID: models.RefText(user.AuthIdentifier())}
}

// continueIDs makes PostgreSQL go on after the ids of the scenario, as the other databases do by themselves.
func (w writer) continueIDs() error {
	if db.From(w.ctx).Dialect() != db.Postgres {
		return nil
	}
	for _, table := range []string{
		"feedback_items", "feedback_comments", "feedback_attachments", "feedback_activities", "feedback_labels",
		"feedback_checklists", "feedback_tasks", "feedback_agent_keys", "feedback_prepared_replies",
	} {
		if _, err := db.Exec(w.ctx, "select setval(pg_get_serial_sequence('"+table+"', 'id'), (select max(id) from "+table+"))"); err != nil {
			return err
		}
	}

	return nil
}

func value(text *string) string {
	if text == nil {
		return ""
	}

	return *text
}
