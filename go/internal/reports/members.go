package reports

import (
	"context"
	"fmt"
	"slices"
	"strings"

	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
)

// Team finds the developers who can be put on a report. The users of the app are not searched: these are the ones whom
// the app notifies, the ones who have opened the board, and the one who asks.
type Team struct {
	Notified func(ctx context.Context) ([]people.Person, error)
	People   people.Directory
}

// Of has the team in the order of their names.
func (t Team) Of(ctx context.Context, asking people.Person) ([]people.Person, error) {
	found, err := t.Notified(ctx)
	if err != nil {
		return nil, err
	}
	openers, err := t.openers(ctx)
	if err != nil {
		return nil, fmt.Errorf("reports: finding who has opened the board: %w", err)
	}

	var team []people.Person
	for _, person := range append(append(slices.Clone(found), openers...), asking) {
		// An address that gets the mails belongs to no user.
		isNew := !slices.ContainsFunc(team, func(other people.Person) bool { return other.Ref == person.Ref })
		if person.Developer && person.Ref.ID != "" && isNew {
			team = append(team, person)
		}
	}
	slices.SortStableFunc(team, func(a, b people.Person) int {
		return strings.Compare(strings.ToLower(a.Label()), strings.ToLower(b.Label()))
	})

	return team, nil
}

func (t Team) openers(ctx context.Context) ([]people.Person, error) {
	visits, err := db.Table("feedback_reads").
		WhereNull("feedback_item_id").
		Distinct().
		Select("reader_type", "reader_id").
		Get[struct {
		Reader models.UserRef `db:",embed"`
	}](ctx)
	if err != nil {
		return nil, err
	}
	refs := make([]models.UserRef, len(visits))
	for i, visit := range visits {
		refs[i] = visit.Reader
	}
	found, err := t.People.Find(ctx, refs)
	if err != nil {
		return nil, err
	}

	openers := make([]people.Person, 0, len(found))
	for _, ref := range refs {
		if person, ok := found[ref]; ok {
			openers = append(openers, person)
		}
	}

	return openers, nil
}

// AddMember puts one of the team on the report.
func (t Team) AddMember(ctx context.Context, id int64, key string, actor people.Person) error {
	team, err := t.Of(ctx, actor)
	if err != nil {
		return err
	}
	i := slices.IndexFunc(team, func(person people.Person) bool { return person.Ref.Key() == key })
	if i < 0 {
		return ErrPlanGone
	}
	added := team[i].Ref

	return change(ctx, id, func(ctx context.Context, _ *models.Report) error {
		_, isNew, err := model.FirstOrCreate[models.Member](ctx, db.Values{"feedback_item_id": id, "member": added}, nil)
		if err != nil || !isNew {
			return err
		}

		return logPlan(ctx, id, models.ActionMemberAdded, models.ActivityProperties{Assignee: new(models.Assignee(added))}, actor.Ref)
	})
}

// RemoveMember takes a person off the report, who may be no developer any more.
func RemoveMember(ctx context.Context, id int64, key string, actor models.UserRef) error {
	return change(ctx, id, func(ctx context.Context, _ *models.Report) error {
		members, err := model.Query[models.Member]().WhereEq("feedback_item_id", id).LockForUpdate().Get(ctx)
		if err != nil {
			return err
		}
		i := slices.IndexFunc(members, func(member models.Member) bool { return member.User.Key() == key })
		if i < 0 {
			return nil
		}
		removed := members[i]
		if err := model.Delete(ctx, &removed); err != nil {
			return err
		}

		return logPlan(ctx, id, models.ActionMemberRemoved, models.ActivityProperties{Assignee: new(models.Assignee(removed.User))}, actor)
	})
}
