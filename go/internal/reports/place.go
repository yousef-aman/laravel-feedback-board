package reports

import (
	"cmp"
	"context"
	"slices"
	"time"

	"go.laravel.com/date"
	"go.laravel.com/db"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// step is in microseconds, as a report without a position stands at the time it was sent.
const step = 1000

// Place is where a developer put a card in its column, or a task in its checklist: right below one, or else right above
// another. With neither, the card stands where it stood last, or at its date.
type Place struct {
	Above *int64
	Below *int64
}

func (p Place) isGiven() bool { return p.Above != nil || p.Below != nil }

// ByPlace sorts the cards of a column from the top. It takes them with the newest first.
func ByPlace[T any](cards []T, of func(card T) (position *int64, sent time.Time)) {
	slices.SortStableFunc(cards, func(a, b T) int { return cmp.Compare(positionOf(of(b)), positionOf(of(a))) })
}

func positionOf(position *int64, sent time.Time) int64 {
	if position != nil {
		return *position
	}

	return sent.UnixMicro()
}

type placed struct {
	ID            int64
	BoardPosition *int64
	CreatedAt     time.Time
}

func (c placed) place() (*int64, time.Time) { return c.BoardPosition, c.CreatedAt }

// take belongs into the transaction that has locked the report.
func (p Place) take(ctx context.Context, report int64, column models.Status) error {
	if !p.isGiven() {
		return nil
	}
	others, err := db.Table("feedback_items").
		WhereEq("status", column).
		WhereNe("id", report).
		Select("id", "board_position", "created_at").
		OrderByDesc("created_at").
		OrderByDesc("id").
		Get[placed](ctx)
	if err != nil {
		return err
	}
	ByPlace(others, placed.place)
	index := p.index(others, func(other placed) int64 { return other.ID })
	if index < 0 {
		return nil
	}

	var position int64
	switch {
	case index == 0:
		position = max(date.Now(ctx).UnixMicro(), positionOf(others[0].place())+step)
	case index == len(others):
		position = positionOf(others[index-1].place()) - step
	default:
		upper, lower := positionOf(others[index-1].place()), positionOf(others[index].place())
		position = upper - step
		if upper-lower > 1 {
			position = lower + (upper-lower)/2
		}
	}
	if err := setPosition(ctx, report, position); err != nil {
		return err
	}

	// There was no room between the two, so what is below moves down as far as needed.
	for _, other := range others[index:] {
		if positionOf(other.place()) < position {
			break
		}
		position -= step
		if err := setPosition(ctx, other.ID, position); err != nil {
			return err
		}
	}

	return nil
}

// index is negative when neither of the two is there any more.
func (p Place) index[T any](others []T, idOf func(other T) int64) int {
	at := func(id *int64) int {
		return slices.IndexFunc(others, func(other T) bool { return id != nil && idOf(other) == *id })
	}
	if above := at(p.Above); above >= 0 {
		return above + 1
	}

	return at(p.Below)
}

// setPosition leaves updated_at alone.
func setPosition(ctx context.Context, report, position int64) error {
	_, err := db.Table("feedback_items").WhereEq("id", report).Update(ctx, db.Values{"board_position": position})

	return err
}
