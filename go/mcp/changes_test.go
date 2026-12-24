package mcp_test

import (
	"fmt"
	"strings"
	"testing"
	"testing/fstest"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/eventtest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

func (a agent) comments(report models.Report) []models.Comment {
	a.t.Helper()
	comments, err := model.Query[models.Comment]().WhereEq("feedback_item_id", report.ID).OrderBy("id").Get(a.Context())
	if err != nil {
		a.t.Fatal(err)
	}

	return comments
}

func (a agent) history(report models.Report, action models.Action) []models.Activity {
	a.t.Helper()
	history, err := model.Query[models.Activity]().WhereEq("feedback_item_id", report.ID).WhereEq("action", action).OrderBy("id").Get(a.Context())
	if err != nil {
		a.t.Fatal(err)
	}

	return history
}

func (a agent) stored(report models.Report) models.Report {
	a.t.Helper()

	return a.Find[models.Report](report.ID)
}

func TestANoteIsForDevelopers(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelNotes, withAgents("off"))
	report := a.report(models.Report{})
	written := eventtest.New(a.Client, eventtest.Only(events.Replied{}))

	got := a.says("add_note", args{"id": report.ID, "body": "Root cause: the \x00cache"})

	comments := a.comments(report)
	if len(comments) != 1 {
		t.Fatalf("the report has the comments %+v", comments)
	}
	note := comments[0]
	if want := fmt.Sprintf("Note %d added to report %d.", note.ID, report.ID); got != want {
		t.Errorf("the answer is %q, want %q", got, want)
	}
	if note.Body != "Root cause: the cache" || !note.IsInternal || note.AuthorRole != models.RoleAI || note.Author != a.omar.Ref() {
		t.Errorf("the note was stored as %+v", note)
	}
	written.AssertDispatchedTimes[events.Replied](1)
	if stored := a.stored(report); stored.Status != models.StatusNew || stored.ReporterActivityAt != nil {
		t.Errorf("the note changed the report to %+v", stored)
	}
}

func TestTheLengthOfANote(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelNotes, withAgents("off"))
	report := a.report(models.Report{})

	for want, bodies := range map[string][]any{
		"The body field is required.":                               {nil, "", "   "},
		"The body field must not be greater than 10000 characters.": {strings.Repeat("ش", 10001)},
		"The body field must be a string.":                          {7, []string{"a"}},
	} {
		for _, body := range bodies {
			a.assertRefused(want, "add_note", args{"id": report.ID, "body": body})
		}
	}
	a.says("add_note", args{"id": report.ID, "body": strings.Repeat("ش", 10000)})
	a.AssertDatabaseCount("feedback_comments", 1)
}

func TestARefusalIsInTheLanguageOfTheApp(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelNotes, withAgents("off"), laraveltest.Env(map[string]string{"APP_LOCALE": "ar", "APP_DEBUG": "false"}), laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Translations = fstest.MapFS{"ar.json": {Data: []byte(`{"The :attribute field is required.": "حقل :attribute مطلوب.", "body": "النص"}`)}}
	}))

	a.assertRefused("حقل النص مطلوب.", "add_note", args{"id": a.report(models.Report{}).ID})
}

func TestLinkingAPullRequest(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelNotes, withAgents("off"))
	report := a.report(models.Report{Status: models.StatusInProgress, Priority: new(models.PriorityHigh), Assignee: a.omar.Ref()})

	for _, address := range []string{"https://github.com/o/r/pull/1", "https://git.test/pr/2"} {
		if got, want := a.says("link_pull_request", args{"id": report.ID, "url": address}), fmt.Sprintf("Pull request linked to report %d.", report.ID); got != want {
			t.Errorf("the answer is %q, want %q", got, want)
		}
		stored := a.stored(report)
		if stored.ExternalRefs == nil || stored.ExternalRefs.V.PullRequest != address {
			t.Errorf("the link was stored as %+v, want %s", stored.ExternalRefs, address)
		}
		if stored.Status != report.Status || *stored.Priority != *report.Priority || stored.Assignee != report.Assignee {
			t.Errorf("the link changed the report to %+v", stored)
		}
	}
	for _, address := range []any{
		nil, "", 7, "http://github.com/o/r/pull/1", "javascript:alert(1)", "https://", "https://omar:secret@github.com/o/r/pull/1",
		"https://github.com/" + strings.Repeat("a", 2048),
	} {
		a.assertRefused("The URL must be an https link to a pull request, at most 2048 characters.", "link_pull_request", args{"id": report.ID, "url": address})
	}
	if stored := a.stored(report); stored.ExternalRefs.V.PullRequest != "https://git.test/pr/2" {
		t.Errorf("a refused link was stored as %+v", stored.ExternalRefs)
	}
}

func TestSettingThePriority(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelDrafts, withAgents("drafts"))
	report := a.report(models.Report{})

	for number, priority := range models.Priorities {
		for range 2 {
			if got, want := a.says("set_priority", args{"id": report.ID, "priority": priority}), fmt.Sprintf("Report %d priority set to %s.", report.ID, priority); got != want {
				t.Errorf("the answer is %q, want %q", got, want)
			}
		}
		if stored := a.stored(report); stored.Priority == nil || *stored.Priority != priority {
			t.Errorf("the priority was stored as %v, want %s", stored.Priority, priority)
		}
		history := a.history(report, models.ActionPriorityChanged)
		if len(history) != number+1 {
			t.Fatalf("%d changes left the history %+v", number+1, history)
		}
		if last := history[number]; last.Actor != a.omar.Ref() || last.Properties.V.To != string(priority) {
			t.Errorf("the change is in the history as %+v", last)
		}
	}

	if got, want := a.says("set_priority", args{"id": report.ID, "priority": nil}), fmt.Sprintf("Report %d priority cleared.", report.ID); got != want {
		t.Errorf("the answer is %q, want %q", got, want)
	}
	if stored := a.stored(report); stored.Priority != nil {
		t.Errorf("the priority is still %s", *stored.Priority)
	}
}

func TestAPriorityThatIsRefused(t *testing.T) {
	t.Parallel()
	a := newAgent(t, models.LevelDrafts, withAgents("drafts"))
	report := a.report(models.Report{Priority: new(models.PriorityHigh)})

	for _, priority := range []string{"critical", "High", ""} {
		a.assertRefused("The selected priority is invalid.", "set_priority", args{"id": report.ID, "priority": priority})
	}
	a.assertRefused("The priority field must be present.", "set_priority", args{"id": report.ID})

	if stored := a.stored(report); stored.Priority == nil || *stored.Priority != models.PriorityHigh {
		t.Errorf("the priority is now %v", stored.Priority)
	}
	a.AssertDatabaseMissing("feedback_activities", db.Values{"feedback_item_id": report.ID})
}
