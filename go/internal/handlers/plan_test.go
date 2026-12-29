package handlers_test

import (
	"context"
	"reflect"
	"slices"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/date"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func TestTheDueDateOfAReport(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})
	told := desk.told()

	set := desk.changed(report, "/due", map[string]any{"due_on": "2026-11-05"})
	if line := set.Feed[0]; textOf(set.DueOn) != "2026-11-05" || line.Action != "due_changed" || textOf(line.To) != "2026-11-05" || textOf(line.Actor) != "Omar" {
		t.Errorf("the report is due on %v after %+v", set.DueOn, line)
	}
	if card := desk.card(desk.dana, report); textOf(card.DueOn) != "2026-11-05" {
		t.Errorf("the card is due on %v", card.DueOn)
	}
	desk.changed(report, "/due", map[string]any{"due_on": "2026-11-05"})
	removed := desk.changed(report, "/due", map[string]any{"due_on": nil})
	if line := removed.Feed[0]; removed.DueOn != nil || line.Action != "due_changed" || line.To != nil {
		t.Errorf("the report is due on %v after %+v", removed.DueOn, line)
	}

	lines := actionsOf(t, desk.Client, report)
	if len(lines) != 2 || lines[1].Properties.V.From != "2026-11-05" {
		t.Errorf("the history has %+v, want two changes", lines)
	}
	told.AssertNothingDispatched()
}

func TestADueDateIsADay(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{DueOn: &date.Date{Year: 2026, Month: 11, Day: 5}})

	for _, body := range []map[string]any{
		{}, {"due_on": "tomorrow"}, {"due_on": "2026-02-30"}, {"due_on": "2026-11-05T10:00:00Z"}, {"due_on": "0026-11-05"},
		{"due_on": "0000-00-00"}, {"due_on": []string{"2026-11-05"}}, {"due_on": 20261105},
	} {
		onlyInvalid(t, desk.change(report, "/due", body), "due_on")
	}
	if due := desk.Find[models.Report](report.ID).DueOn; due == nil || due.String() != "2026-11-05" {
		t.Errorf("the report is due on %v", due)
	}
}

// notifying is an app that writes to these users about new reports.
func notifying(find func(ctx context.Context) ([]testapp.User, error)) laraveltest.Option {
	return laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Packages = []laravel.Package{feedbackboard.New[testapp.User]().NotifyDevelopers(find)}
	})
}

func TestTheTeam(t *testing.T) {
	t.Parallel()
	var notified []testapp.User
	desk := newDesk(t, notifying(func(context.Context) ([]testapp.User, error) { return notified, nil }))
	add := func(name string, developer bool) *testapp.User {
		return testapp.CreateUser(t, desk.Client, testapp.User{Name: name, Email: name + "@example.test", IsDeveloper: developer})
	}
	sara, former, gone := add("sara", true), add("Former", true), add("Gone", true)
	add("Unseen", true)
	// Omar opens the board and gets the mails, and is one of the team.
	for _, opener := range []*testapp.User{sara, former, gone, desk.omar} {
		desk.board(opener)
	}
	notified = []testapp.User{*desk.omar, *desk.lena, *add("Bilal", true)}
	former.IsDeveloper = false
	if err := model.Save(desk.Context(), former); err != nil {
		t.Fatal(err)
	}
	if err := model.Delete(desk.Context(), gone); err != nil {
		t.Fatal(err)
	}

	var team struct{ Data []member }
	decode(t, desk.ActingAs(desk.dana).GetJSON(developersPath+"/team").AssertOK().Body, &team)

	want := []member{{notified[2].Ref().Key(), "Bilal"}, {desk.dana.Ref().Key(), "Dana"}, {desk.omar.Ref().Key(), "Omar"}, {sara.Ref().Key(), "sara"}}
	if !slices.Equal(team.Data, want) {
		t.Errorf("the team is %v, want %v", team.Data, want)
	}
}

func TestTheMembersOfAReport(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})
	desk.board(desk.dana)
	told := desk.told()
	dana := map[string]any{"member": desk.dana.Ref().Key(), "on": true}

	for range 2 {
		added := desk.changed(report, "/members", dana)
		if want := []member{{desk.dana.Ref().Key(), "Dana"}}; !slices.Equal(added.Members, want) {
			t.Errorf("the members are %v, want %v", added.Members, want)
		}
		if line := added.Feed[0]; line.Action != "member_added" || textOf(line.Actor) != "Omar" || textOf(line.Assignee) != "Dana" {
			t.Errorf("the feed starts with %+v", line)
		}
	}
	if card := desk.card(desk.omar, report); !slices.Equal(card.Members, []string{"Dana"}) {
		t.Errorf("the card has the members %v", card.Members)
	}
	dana["on"] = false
	for range 2 {
		removed := desk.changed(report, "/members", dana)
		if line := removed.Feed[0]; len(removed.Members) != 0 || line.Action != "member_removed" || textOf(line.Assignee) != "Dana" {
			t.Errorf("the members are %v after %+v", removed.Members, line)
		}
	}

	if lines := actionsOf(t, desk.Client, report); len(lines) != 2 {
		t.Errorf("the history has %+v, want two changes", lines)
	}
	told.AssertNothingDispatched()
}

func TestAMemberWhoseAccountIsGone(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})
	desk.changed(report, "/members", map[string]any{"member": desk.omar.Ref().Key(), "on": true})
	if err := model.Delete(desk.Context(), desk.omar); err != nil {
		t.Fatal(err)
	}

	name := "#" + desk.omar.AuthIdentifier()
	if got := desk.open(desk.dana, report).Members; len(got) != 1 || got[0].Name != name {
		t.Errorf("the members are %v, want %s", got, name)
	}
	if got := desk.card(desk.dana, report).Members; !slices.Equal(got, []string{name}) {
		t.Errorf("the card has the members %v, want %s", got, name)
	}
	removed := desk.ActingAs(desk.dana).PostJSON(developerPath(report)+"/members", map[string]any{"member": desk.omar.Ref().Key(), "on": false})
	if got := developerReportOf(t, removed.AssertOK()).Members; len(got) != 0 {
		t.Errorf("the members are %v, want none", got)
	}
}

func TestWhoIsNeverAMember(t *testing.T) {
	t.Parallel()
	var notified []testapp.User
	desk := newDesk(t, notifying(func(context.Context) ([]testapp.User, error) { return notified, nil }))
	notified = []testapp.User{*desk.lena}
	report := desk.report(models.Report{})

	for name, key := range map[string]string{
		"a reporter":                         desk.lena.Ref().Key(),
		"the id of a user":                   desk.omar.AuthIdentifier(),
		"the type and id of a user":          "user:" + desk.omar.AuthIdentifier(),
		"a developer who is not in the team": desk.dana.Ref().Key(),
	} {
		t.Run(name, func(t *testing.T) {
			desk.change(report, "/members", map[string]any{"member": key, "on": true}).AssertConflict().
				AssertJSONPath("code", "gone").AssertJSONPath("data.id", report.ID).AssertJSONPath("data.members", []any{})
		})
	}
	for name, body := range map[string]map[string]any{
		"member": {"on": true}, "on": {"member": desk.omar.Ref().Key()},
	} {
		onlyInvalid(t, desk.change(report, "/members", body), name)
	}
	desk.AssertDatabaseEmpty("feedback_item_members").AssertDatabaseEmpty("feedback_activities")
}

type labelsAnswer struct{ Data []label }

type label struct {
	ID    int64
	Name  string
	Color models.Color
}

// label adds a label to the board.
func (d desk) label(name string) label {
	d.t.Helper()
	var added struct {
		Data struct {
			ID     int64
			Labels []label
		}
	}
	decode(d.t, d.ActingAs(d.omar).PostJSON(developersPath+"/labels", map[string]any{"name": name, "color": "red"}).AssertCreated().Body, &added)
	last := added.Data.Labels[len(added.Data.Labels)-1]
	if last != (label{added.Data.ID, name, models.ColorRed}) {
		d.t.Errorf("the label %d was added as %+v", added.Data.ID, last)
	}

	return last
}

func TestTheLabelsOfTheBoard(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})
	billing, phones := desk.label("Billing"), desk.label("Phones")
	labels := func(path string, body map[string]any) []label {
		t.Helper()
		var answer labelsAnswer
		decode(t, desk.ActingAs(desk.dana).PostJSON(developersPath+path, body).AssertOK().Body, &answer)

		return answer.Data
	}
	path := "/labels/" + textOfID(phones.ID)

	for range 2 {
		if got := desk.changed(report, "/labels", map[string]any{"label": phones.ID, "on": true}).Labels; !slices.Equal(got, []int64{phones.ID}) {
			t.Errorf("the report has the labels %v", got)
		}
	}
	want := []label{billing, {phones.ID, "Tablets", models.ColorBlue}}
	if got := labels(path, map[string]any{"name": " Tablets ", "color": "blue"}); !slices.Equal(got, want) {
		t.Errorf("the labels are %v, want %v", got, want)
	}
	var board struct{ Data struct{ Labels []label } }
	decode(t, desk.ActingAs(desk.dana).GetJSON(developersPath).AssertOK().Body, &board)
	if !slices.Equal(board.Data.Labels, want) || !slices.Equal(desk.card(desk.dana, report).Labels, []int64{phones.ID}) {
		t.Errorf("the board has the labels %v, want %v", board.Data.Labels, want)
	}
	for range 2 {
		if got := labels(path+"/delete", nil); !slices.Equal(got, []label{billing}) {
			t.Errorf("the labels are %v, want only %v", got, billing)
		}
	}
	if got := desk.open(desk.omar, report).Labels; len(got) != 0 {
		t.Errorf("the report has the labels %v, want none", got)
	}
	desk.AssertDatabaseEmpty("feedback_item_label").AssertDatabaseEmpty("feedback_activities")
}

func TestAMarkCanBeWrittenAsANumber(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})
	phones, list := desk.label("Phones"), desk.checklist(report, "Now", "Find it")
	desk.changed(report, "/labels", map[string]any{"label": phones.ID, "on": "1"})
	desk.changed(report, "/members", map[string]any{"member": desk.omar.Ref().Key(), "on": 1})

	changed := desk.changed(report, "/tasks/"+textOfID(list.Tasks[0].ID), map[string]any{"done": "1"})

	if len(changed.Labels) != 1 || len(changed.Members) != 1 || !changed.Checklists[0].Tasks[0].Done {
		t.Errorf("the plan is %v, %v and %+v", changed.Labels, changed.Members, changed.Checklists)
	}
}

func TestALabelComesOffOneReport(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report, other := desk.report(models.Report{}), desk.report(models.Report{})
	phones := desk.label("Phones")
	for _, report := range []models.Report{report, other} {
		desk.changed(report, "/labels", map[string]any{"label": phones.ID, "on": true})
	}

	for range 2 {
		if got := desk.changed(report, "/labels", map[string]any{"label": phones.ID, "on": false}).Labels; len(got) != 0 {
			t.Errorf("the report has the labels %v, want none", got)
		}
	}
	if got := desk.open(desk.omar, other).Labels; !slices.Equal(got, []int64{phones.ID}) {
		t.Errorf("the other report has the labels %v", got)
	}
}

func TestTheFieldsOfALabelAreChecked(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	omar := desk.ActingAs(desk.omar)
	phones := desk.label("Phones")

	for name, test := range map[string]struct {
		body  map[string]any
		field string
	}{
		"no name":                 {map[string]any{"color": "red"}, "name"},
		"an empty name":           {map[string]any{"name": " ", "color": "red"}, "name"},
		"a name that is too long": {map[string]any{"name": longText(51), "color": "red"}, "name"},
		"no color":                {map[string]any{"name": "Phones"}, "color"},
		"a color of its own":      {map[string]any{"name": "Phones", "color": "#ff0000"}, "color"},
	} {
		t.Run(name, func(t *testing.T) {
			onlyInvalid(t, omar.PostJSON(developersPath+"/labels", test.body), test.field)
			onlyInvalid(t, omar.PostJSON(developersPath+"/labels/"+textOfID(phones.ID), test.body), test.field)
		})
	}
	desk.AssertDatabaseCount("feedback_labels", 1).AssertDatabaseHas("feedback_labels", map[string]any{"name": "Phones", "color": "red"})
	omar.PostJSON(developersPath+"/labels", map[string]any{"name": longText(50), "color": "pink"}).AssertCreated()
}

func TestALabelThatIsGone(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	report := desk.report(models.Report{})
	phones := desk.label("Phones")
	omar := desk.ActingAs(desk.omar)

	desk.change(report, "/labels", map[string]any{"label": phones.ID + 1, "on": true}).AssertConflict().
		AssertJSONPath("code", "gone").AssertJSONPath("data.id", report.ID).AssertJSONPath("data.labels", []any{})
	refused := omar.PostJSON(developersPath+"/labels/"+textOfID(phones.ID+1), map[string]any{"name": "Tablets", "color": "blue"})
	refused.AssertConflict().AssertJSONPath("code", "gone")
	var labels labelsAnswer
	decode(t, refused.Body, &labels)
	if !reflect.DeepEqual(labels.Data, []label{phones}) {
		t.Errorf("the refusal has the labels %v, want %v", labels.Data, phones)
	}

	desk.change(report, "/labels", map[string]any{"label": phones.ID + 1, "on": false}).AssertOK()
	omar.PostJSON(developersPath+"/labels/99999999999999999999/delete", nil).AssertOK()
	omar.PostJSON(developersPath+"/labels/phones/delete", nil).AssertNotFound()
	desk.AssertDatabaseCount("feedback_labels", 1)
}
