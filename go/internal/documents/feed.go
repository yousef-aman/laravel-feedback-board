package documents

import (
	"cmp"
	"context"
	"slices"

	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

type CommentEntry struct {
	Kind        string        `json:"kind"`
	ID          int64         `json:"id"`
	Role        models.Role   `json:"role"`
	Name        *string       `json:"name"`
	Internal    bool          `json:"internal"`
	Body        string        `json:"body"`
	Format      models.Format `json:"format"`
	EditedAt    *api.Time     `json:"edited_at"`
	Editable    bool          `json:"editable"`
	CreatedAt   api.Time      `json:"created_at"`
	Attachments []File        `json:"attachments"`
	WrittenBy   *Writer       `json:"written_by"`
}

type ActivityEntry struct {
	Kind      string         `json:"kind"`
	ID        int64          `json:"id"`
	Action    models.Action  `json:"action"`
	Actor     *string        `json:"actor"`
	From      *models.Status `json:"from"`
	To        *string        `json:"to"`
	Assignee  *string        `json:"assignee"`
	CreatedAt api.Time       `json:"created_at"`
}

// unassigned is how the feed calls an assignment to nobody.
const unassigned models.Action = "unassigned"

type history struct {
	comments   []models.Comment
	activities []models.Activity
}

func historyOf(ctx context.Context, report int64) (history, error) {
	comments, err := model.Query[models.Comment]().
		WhereEq("feedback_item_id", report).
		OrderByDesc("id").
		Get(ctx)
	if err != nil {
		return history{}, err
	}
	activities, err := model.Query[models.Activity]().
		WhereEq("feedback_item_id", report).
		// The comment itself says it.
		WhereNe("action", models.ActionReplied).
		OrderByDesc("id").
		Get(ctx)

	return history{comments: comments, activities: activities}, err
}

func (h history) people() []models.UserRef {
	var people []models.UserRef
	for _, comment := range h.comments {
		people = append(people, comment.Author)
	}
	for _, activity := range h.activities {
		people = append(people, activity.Actor, assignee(activity))
	}

	return people
}

// feed has the latest first, and a comment before what was done in the same second.
func feed(ctx context.Context, developer models.UserRef, report models.Report, history history, attachments []models.Attachment, sent map[int64]models.PreparedReply, names names) ([]any, error) {
	files := map[int64][]models.Attachment{}
	for _, file := range attachments {
		if file.CommentID != nil {
			files[*file.CommentID] = append(files[*file.CommentID], file)
		}
	}

	type entry struct {
		second   int64
		document any
	}
	entries := make([]entry, 0, len(history.comments)+len(history.activities))
	for _, comment := range history.comments {
		document, err := commentEntry(ctx, report, comment, files[comment.ID], names)
		if err != nil {
			return nil, err
		}
		document.Editable = report.Status.TakesEdits() && comment.WrittenBy(developer)
		if reply, ok := sent[comment.ID]; ok {
			document.WrittenBy = new(writer(reply, names))
		}
		entries = append(entries, entry{comment.CreatedAt.Unix(), document})
	}
	for _, activity := range history.activities {
		entries = append(entries, entry{activity.CreatedAt.Unix(), activityEntry(activity, names)})
	}
	// The comments come first already, and the higher id of each kind.
	slices.SortStableFunc(entries, func(a, b entry) int { return cmp.Compare(b.second, a.second) })

	documents := make([]any, len(entries))
	for i, entry := range entries {
		documents[i] = entry.document
	}

	return documents, nil
}

func commentEntry(ctx context.Context, report models.Report, comment models.Comment, attachments []models.Attachment, names names) (CommentEntry, error) {
	files, err := newFiles(ctx, attachments)
	name := names.of(comment.Author)
	if name == nil && comment.AuthorRole == models.RoleReporter {
		name = reporterLabel(report.ReporterName, report.ReporterEmail)
	}

	return CommentEntry{
		Kind:        "comment",
		ID:          comment.ID,
		Role:        comment.AuthorRole,
		Name:        name,
		Internal:    comment.IsInternal,
		Body:        comment.Body,
		Format:      comment.Format(),
		EditedAt:    (*api.Time)(comment.EditedAt),
		CreatedAt:   api.Time(comment.CreatedAt),
		Attachments: files,
	}, err
}

func activityEntry(activity models.Activity, names names) ActivityEntry {
	entry := ActivityEntry{
		Kind:      "activity",
		ID:        activity.ID,
		Action:    activity.Action,
		Actor:     names.of(activity.Actor),
		From:      activity.FromStatus,
		CreatedAt: api.Time(activity.CreatedAt),
	}
	var properties models.ActivityProperties
	if activity.Properties != nil {
		properties = activity.Properties.V
	}
	switch activity.Action {
	case models.ActionStatusChanged:
		entry.To = (*string)(activity.ToStatus)
	case models.ActionPriorityChanged:
		if slices.Contains(models.Priorities, models.Priority(properties.To)) {
			entry.To = &properties.To
		}
	case models.ActionTypeChanged, models.ActionDueChanged:
		entry.To = filled(properties.To)
	case models.ActionAssigned:
		entry.Assignee = names.of(assignee(activity))
		if properties.Assignee != nil && properties.Assignee.ID == "" {
			entry.Action = unassigned
		}
	case models.ActionMemberAdded, models.ActionMemberRemoved:
		entry.Assignee = names.of(assignee(activity))
	}

	return entry
}

// aboutSomeone are the actions that name a person beside the actor.
var aboutSomeone = []models.Action{models.ActionAssigned, models.ActionMemberAdded, models.ActionMemberRemoved}

// assignee is nobody for an activity that says nothing about one.
func assignee(activity models.Activity) models.UserRef {
	if !slices.Contains(aboutSomeone, activity.Action) || activity.Properties == nil || activity.Properties.V.Assignee == nil {
		return models.UserRef{}
	}
	assignee := models.UserRef(*activity.Properties.V.Assignee)
	// An older row of the package for PHP has the key alone, which is sure to be of a user only when they took the report
	// themselves.
	if assignee.Type == "" && assignee.ID == activity.Actor.ID {
		return activity.Actor
	}

	return assignee
}
