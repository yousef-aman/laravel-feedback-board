package documents

import (
	"context"
	"fmt"
	"time"

	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/files"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

type Board struct {
	Reports []Card  `json:"reports"`
	Labels  []Label `json:"labels"`
	Numbers Numbers `json:"numbers"`
}

type Card struct {
	ID          int64            `json:"id"`
	Type        models.Type      `json:"type"`
	Title       string           `json:"title"`
	Status      models.Status    `json:"status"`
	Priority    *models.Priority `json:"priority"`
	CreatedAt   api.Time         `json:"created_at"`
	Reporter    *string          `json:"reporter"`
	Assignee    *string          `json:"assignee"`
	Cover       *File            `json:"cover"`
	Replies     int64            `json:"replies"`
	Internal    int64            `json:"internal"`
	Attachments int64            `json:"attachments"`
	News        News             `json:"news"`
	Answer      *models.Answer   `json:"answer"`
	Prepared    bool             `json:"prepared"`
	Labels      []int64          `json:"labels"`
	DueOn       *date.Date       `json:"due_on"`
	Members     []string         `json:"members"`
	Tasks       *TaskCount       `json:"tasks"`
}

type TaskCount struct {
	Done  int64 `json:"done"`
	Total int64 `json:"total"`
}

// News is what a developer has not seen yet.
type News struct {
	New    bool  `json:"new"`
	Unread int64 `json:"unread"`
}

// cardRow leaves out the long columns, as the board has every report there is.
type cardRow struct {
	ID             int64
	Type           models.Type
	Title          string
	Status         models.Status
	Priority       *models.Priority
	CreatedAt      time.Time
	ResolvedAt     *time.Time
	Reporter       models.UserRef `db:",embed"`
	ReporterName   *string
	ReporterEmail  *string
	ReporterAnswer *models.Answer
	Assignee       models.UserRef `db:",embed"`
	ReadAt         *time.Time
	Replies        int64
	Internal       int64
	Attachments    int64
	Unread         int64
	BoardPosition  *int64
	DueOn          *date.Date
	Tasks          int64
	DoneTasks      int64
}

func (r cardRow) tasks() *TaskCount {
	if r.Tasks == 0 {
		return nil
	}

	return &TaskCount{Done: r.DoneTasks, Total: r.Tasks}
}

// Board has the newest report first, except where a developer has put a card somewhere else.
func (d ForDevelopers) Board(ctx context.Context, developer models.UserRef) (*Board, error) {
	start, err := reports.FirstVisit(ctx, developer)
	if err != nil {
		return nil, err
	}
	rows, err := cardRows(ctx, developer, start)
	if err != nil {
		return nil, fmt.Errorf("documents: finding the cards of the board: %w", err)
	}
	reports.ByPlace(rows, func(row cardRow) (*int64, time.Time) { return row.BoardPosition, row.CreatedAt })
	covers, err := covers(ctx)
	if err != nil {
		return nil, fmt.Errorf("documents: finding the covers of the board: %w", err)
	}
	waiting, err := d.withWaitingReply(ctx)
	if err != nil {
		return nil, fmt.Errorf("documents: finding the prepared replies of the board: %w", err)
	}
	plans, err := findCardPlans(ctx)
	if err != nil {
		return nil, fmt.Errorf("documents: finding the plans of the board: %w", err)
	}
	mentioned := plans.people()
	for _, row := range rows {
		mentioned = append(mentioned, row.Assignee)
	}
	names, err := namesOf(ctx, d.Replies.People, mentioned)
	if err != nil {
		return nil, err
	}

	board := &Board{Reports: make([]Card, len(rows))}
	for i, row := range rows {
		isOwn := row.Reporter == developer
		board.Reports[i] = Card{
			ID:          row.ID,
			Type:        row.Type,
			Title:       row.Title,
			Status:      row.Status,
			Priority:    row.Priority,
			CreatedAt:   api.Time(row.CreatedAt),
			Reporter:    reporterLabel(row.ReporterName, row.ReporterEmail),
			Assignee:    names.of(row.Assignee),
			Cover:       covers[row.ID],
			Replies:     row.Replies,
			Internal:    row.Internal,
			Attachments: row.Attachments,
			News: News{
				New:    row.ReadAt == nil && row.Status.Open() && row.CreatedAt.After(start) && !isOwn,
				Unread: row.Unread,
			},
			Answer:   row.ReporterAnswer,
			Prepared: row.Status.Open() && waiting[row.ID],
			Labels:   plans.labels[row.ID],
			DueOn:    row.DueOn,
			Members:  plans.names(row.ID, names),
			Tasks:    row.tasks(),
		}
	}
	if board.Labels, err = Labels(ctx); err != nil {
		return nil, err
	}
	board.Numbers, err = d.numbers(ctx, rows)

	return board, err
}

func cardRows(ctx context.Context, developer models.UserRef, start time.Time) ([]cardRow, error) {
	comments := db.Table("feedback_comments").
		SelectRaw("count(*)").
		WhereColumn("feedback_comments.feedback_item_id", "=", "feedback_items.id")
	unread := comments.
		// Nobody is the author of what an agent wrote without a key.
		WhereGroup(func(q *db.Query) *db.Query {
			return q.WhereNull("feedback_comments.author_type").
				OrWhereNe("feedback_comments.author_type", developer.Type).
				OrWhereNe("feedback_comments.author_id", developer.ID)
		}).
		WhereGroup(func(q *db.Query) *db.Query {
			return q.WhereColumn("feedback_comments.created_at", ">", "feedback_reads.read_at").
				OrWhereGroup(func(q *db.Query) *db.Query {
					return q.WhereNull("feedback_reads.read_at").WhereGt("feedback_comments.created_at", start)
				})
		})
	attachments := db.Table("feedback_attachments").
		SelectRaw("count(*)").
		WhereColumn("feedback_attachments.feedback_item_id", "=", "feedback_items.id")
	tasks := db.Table("feedback_tasks").
		SelectRaw("count(*)").
		Join("feedback_checklists", "feedback_checklists.id", "=", "feedback_tasks.feedback_checklist_id").
		WhereColumn("feedback_checklists.feedback_item_id", "=", "feedback_items.id")

	return db.Table("feedback_items").
		// One row at most: a developer has one read of a report.
		LeftJoinOn("feedback_reads", func(q *db.Query) *db.Query {
			return q.WhereColumn("feedback_reads.feedback_item_id", "=", "feedback_items.id").
				WhereEq("feedback_reads.reader_type", developer.Type).
				WhereEq("feedback_reads.reader_id", developer.ID)
		}).
		Select(
			"feedback_items.id", "feedback_items.type", "feedback_items.title", "feedback_items.status", "feedback_items.priority",
			"feedback_items.created_at", "feedback_items.resolved_at", "feedback_items.reporter_type", "feedback_items.reporter_id",
			"feedback_items.reporter_name", "feedback_items.reporter_email", "feedback_items.reporter_answer",
			"feedback_items.assignee_type", "feedback_items.assignee_id", "feedback_items.board_position", "feedback_items.due_on",
			"feedback_reads.read_at",
		).
		SelectSub(comments.WhereEq("feedback_comments.is_internal", false), "replies").
		SelectSub(comments.WhereEq("feedback_comments.is_internal", true), "internal").
		SelectSub(unread, "unread").
		SelectSub(attachments, "attachments").
		SelectSub(tasks, "tasks").
		SelectSub(tasks.WhereEq("feedback_tasks.done", true), "done_tasks").
		OrderByDesc("feedback_items.created_at").
		OrderByDesc("feedback_items.id").
		Get[cardRow](ctx)
}

func covers(ctx context.Context) (map[int64]*File, error) {
	// A subquery, as the keys of all reports would be too many parameters for a database.
	first := db.Table("feedback_attachments").
		SelectRaw("min(id)").
		WhereNull("feedback_comment_id").
		WhereIn("mime", files.ImageTypes()).
		GroupBy("feedback_item_id")
	found, err := model.Query[models.Attachment]().WhereIn("id", first).Get(ctx)
	if err != nil {
		return nil, err
	}

	covers := make(map[int64]*File, len(found))
	for _, file := range found {
		if covers[file.ReportID], err = cover(ctx, []models.Attachment{file}); err != nil {
			return nil, err
		}
	}

	return covers, nil
}

func (d ForDevelopers) withWaitingReply(ctx context.Context) (map[int64]bool, error) {
	if !d.Replies.Enabled {
		return nil, nil
	}
	found, err := model.Query[models.PreparedReply]().
		WhereIn("state", models.WaitingReplies).
		Pluck[int64](ctx, "feedback_item_id")
	if err != nil {
		return nil, err
	}

	waiting := make(map[int64]bool, len(found))
	for _, report := range found {
		waiting[report] = true
	}

	return waiting, nil
}
