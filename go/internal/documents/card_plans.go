package documents

import (
	"context"

	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

// cardPlans have what the cards of the board show of the plans, by report.
type cardPlans struct {
	labels  map[int64][]int64
	members map[int64][]models.UserRef
}

// findCardPlans reads all rows, as the board has every report there is.
func findCardPlans(ctx context.Context) (cardPlans, error) {
	plans := cardPlans{labels: map[int64][]int64{}, members: map[int64][]models.UserRef{}}
	links, err := db.Table("feedback_item_label").OrderBy("feedback_label_id").Get[struct {
		ReportID int64 `db:"feedback_item_id"`
		LabelID  int64 `db:"feedback_label_id"`
	}](ctx)
	if err != nil {
		return plans, err
	}
	for _, link := range links {
		plans.labels[link.ReportID] = append(plans.labels[link.ReportID], link.LabelID)
	}
	members, err := model.Query[models.Member]().OrderBy("id").Get(ctx)
	if err != nil {
		return plans, err
	}
	for _, member := range members {
		plans.members[member.ReportID] = append(plans.members[member.ReportID], member.User)
	}

	return plans, nil
}

func (p cardPlans) people() []models.UserRef {
	var people []models.UserRef
	for _, members := range p.members {
		people = append(people, members...)
	}

	return people
}

func (p cardPlans) names(report int64, names names) []string {
	members := make([]string, len(p.members[report]))
	for i, member := range p.members[report] {
		members[i] = names.label(member)
	}

	return members
}
