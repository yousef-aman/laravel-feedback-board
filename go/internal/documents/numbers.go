package documents

import (
	"context"
	"fmt"
	"slices"
	"time"

	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

const numbersDays = 30

// Numbers is what happened on the board lately.
type Numbers struct {
	// Median is how many seconds a resolution took, and nil without one.
	Median   *int64 `json:"median"`
	Resolved int    `json:"resolved"`
	// ByAgent is nil in an app without prepared replies.
	ByAgent   *int `json:"by_agent"`
	Confirmed int  `json:"confirmed"`
	NotYet    int  `json:"not_yet"`
}

func (d ForDevelopers) numbers(ctx context.Context, rows []cardRow) (Numbers, error) {
	since := date.Now(ctx).AddDate(0, 0, -numbersDays).Truncate(time.Second)

	var numbers Numbers
	var seconds []int64
	var resolutions []resolution
	for _, row := range rows {
		if row.Status != models.StatusResolved && row.Status != models.StatusClosed || row.ResolvedAt == nil || row.ResolvedAt.Before(since) {
			continue
		}
		numbers.Resolved++
		if row.ReporterAnswer != nil && *row.ReporterAnswer == models.AnswerFixed {
			numbers.Confirmed++
		}
		seconds = append(seconds, max(0, row.ResolvedAt.Unix()-row.CreatedAt.Unix()))
		resolutions = append(resolutions, resolution{row.ID, row.ResolvedAt.UnixMicro()})
	}
	numbers.Median = median(seconds)

	if d.Replies.Enabled {
		sent, err := sentSince(ctx, since)
		if err != nil {
			return numbers, fmt.Errorf("documents: finding the replies that agents wrote: %w", err)
		}
		numbers.ByAgent = new(0)
		for _, resolution := range resolutions {
			if sent[resolution] {
				*numbers.ByAgent++
			}
		}
	}

	var err error
	numbers.NotYet, err = model.Query[models.Activity]().
		WhereEq("action", models.ActionReporterReopened).
		WhereGe("created_at", since).
		Count(ctx)
	if err != nil {
		return numbers, fmt.Errorf("documents: counting the reports that were reopened: %w", err)
	}

	return numbers, nil
}

// resolution is a report with the moment of its resolution, in microseconds.
type resolution struct {
	report int64
	at     int64
}

// sentSince has the resolutions that came with a prepared reply. A later one, by hand, has another moment.
func sentSince(ctx context.Context, since time.Time) (map[resolution]bool, error) {
	type row struct {
		FeedbackItemID int64
		SentAt         time.Time
	}
	found, err := db.Table("feedback_prepared_replies").
		Select("feedback_item_id", "sent_at").
		WhereEq("outcome", models.StatusResolved).
		WhereGe("sent_at", since).
		Get[row](ctx)
	if err != nil {
		return nil, err
	}

	sent := make(map[resolution]bool, len(found))
	for _, reply := range found {
		sent[resolution{reply.FeedbackItemID, reply.SentAt.UnixMicro()}] = true
	}

	return sent, nil
}

func median(seconds []int64) *int64 {
	if len(seconds) == 0 {
		return nil
	}
	slices.Sort(seconds)
	middle := len(seconds) / 2
	if len(seconds)%2 == 1 {
		return &seconds[middle]
	}

	return new((seconds[middle-1] + seconds[middle]) / 2)
}
