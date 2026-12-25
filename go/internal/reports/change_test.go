package reports_test

import (
	"context"
	"encoding/json/v2"
	"errors"
	"slices"
	"strings"
	"testing"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func same(got, want *time.Time) bool {
	return got == nil && want == nil || got != nil && want != nil && got.Equal(*want)
}

func TestAMoveIsStoredLoggedAndTold(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	now := d.FreezeSecond().Now()
	report := d.report(models.Report{})
	told := d.events()

	d.move(report, models.StatusInReview, d.omar)
	d.move(report, models.StatusInProgress, d.dana)

	stored := d.stored(report)
	if stored.Status != models.StatusInProgress || stored.ResolvedAt != nil || !same(stored.ReporterActivityAt, &now) {
		t.Errorf("the report was stored as %+v", stored)
	}
	history := d.history(report)
	if len(history) != 2 {
		t.Fatalf("the history has %d lines, want 2", len(history))
	}
	for i, want := range []models.Activity{
		{Actor: d.omar.Ref(), FromStatus: new(models.StatusNew), ToStatus: new(models.StatusInReview)},
		{Actor: d.dana.Ref(), FromStatus: new(models.StatusInReview), ToStatus: new(models.StatusInProgress)},
	} {
		got := history[i]
		if got.Action != models.ActionStatusChanged || got.Actor != want.Actor || *got.FromStatus != *want.FromStatus || *got.ToStatus != *want.ToStatus {
			t.Errorf("line %d of the history is %+v, want %+v", i, got, want)
		}
	}
	want := []events.StatusChanged{
		{ReportID: report.ID, From: "new", To: "in_review", ActorID: d.omar.AuthIdentifier()},
		{ReportID: report.ID, From: "in_review", To: "in_progress", ActorID: d.dana.AuthIdentifier()},
	}
	if got := told.Dispatched[events.StatusChanged](); !slices.Equal(got, want) {
		t.Errorf("listeners heard %+v, want %+v", got, want)
	}
}

func TestAMoveToTheSameStatusChangesNothing(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	told := d.events()
	for _, status := range []models.Status{models.StatusNew, models.StatusResolved} {
		before := d.stored(d.report(models.Report{Status: status, ResolvedAt: new(d.Now()), ReporterAnswer: new(models.AnswerFixed)}))
		d.Travel(time.Minute)

		d.move(before, status, d.omar)

		stored := d.stored(before)
		if !stored.UpdatedAt.Equal(before.UpdatedAt) || !same(stored.ResolvedAt, before.ResolvedAt) || stored.ReporterAnswer == nil {
			t.Errorf("%s: the report was stored as %+v, want %+v", status, stored, before)
		}
	}
	d.AssertDatabaseEmpty("feedback_activities")
	told.AssertNothingDispatched()
}

func TestTheMomentOfAResolution(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	for to, keeps := range map[models.Status]bool{
		models.StatusClosed:     true,
		models.StatusDeclined:   true,
		models.StatusNew:        false,
		models.StatusInProgress: false,
	} {
		report := d.report(models.Report{})
		resolvedAt := d.FreezeSecond().Now()
		d.move(report, models.StatusResolved, d.omar)
		if stored := d.stored(report); !same(stored.ResolvedAt, &resolvedAt) {
			t.Errorf("resolved at %v, want %v", stored.ResolvedAt, resolvedAt)
		}

		d.Travel(time.Minute)
		d.move(report, to, d.omar)

		if stored := d.stored(report); (stored.ResolvedAt != nil) != keeps || keeps && !stored.ResolvedAt.Equal(resolvedAt) {
			t.Errorf("%s: resolved at %v, want it kept: %t", to, stored.ResolvedAt, keeps)
		}
	}
}

func TestAnAnswerBelongsToOneResolution(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	for _, test := range []struct {
		from, to models.Status
		keeps    bool
	}{
		{models.StatusResolved, models.StatusClosed, true},
		{models.StatusResolved, models.StatusInProgress, false},
		{models.StatusClosed, models.StatusNew, false},
		{models.StatusInReview, models.StatusInProgress, true},
		{models.StatusInReview, models.StatusClosed, true},
		{models.StatusInReview, models.StatusResolved, false},
	} {
		report := d.report(models.Report{Status: test.from, ReporterAnswer: new(models.AnswerNotFixed), ReporterAnsweredAt: new(d.Now())})

		d.move(report, test.to, d.omar)

		if stored := d.stored(report); (stored.ReporterAnswer != nil) != test.keeps || (stored.ReporterAnsweredAt != nil) != test.keeps {
			t.Errorf("%s to %s left the answer %v of %v, want it kept: %t", test.from, test.to, stored.ReporterAnswer, stored.ReporterAnsweredAt, test.keeps)
		}
	}
}

func TestAScreenThatMissedTheReporterReopening(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	reopened := models.Report{Status: models.StatusInProgress, ReporterAnswer: new(models.AnswerNotFixed)}
	report := d.report(reopened)

	for _, to := range []models.Status{models.StatusClosed, models.StatusInReview, models.StatusInProgress} {
		err := reports.ChangeStatus(d.Context(), report.ID, reports.Move{To: to, Shown: models.StatusResolved}, d.omar.Ref())
		if !errors.Is(err, reports.ErrReopened) {
			t.Errorf("moving to %s gave %v, want %v", to, err, reports.ErrReopened)
		}
	}
	if stored := d.stored(report); stored.Status != models.StatusInProgress || stored.ReporterAnswer == nil {
		t.Errorf("the report was stored as %+v", stored)
	}
	d.AssertDatabaseEmpty("feedback_activities")

	for name, test := range map[string]struct {
		report models.Report
		shown  models.Status
	}{
		"the screen shows the report as it is": {reopened, models.StatusInProgress},
		"no screen was involved":               {reopened, ""},
		"a developer reopened it":              {models.Report{Status: models.StatusInProgress}, models.StatusResolved},
		"the reporter answered that it works":  {models.Report{Status: models.StatusClosed, ReporterAnswer: new(models.AnswerFixed)}, models.StatusResolved},
		"it was resolved again":                {models.Report{Status: models.StatusResolved, ReporterAnswer: new(models.AnswerNotFixed)}, models.StatusResolved},
	} {
		if err := reports.ChangeStatus(d.Context(), d.report(test.report).ID, reports.Move{To: models.StatusInReview, Shown: test.shown}, d.omar.Ref()); err != nil {
			t.Errorf("%s: %v", name, err)
		}
	}
}

func TestAPriorityIsStoredAndLogged(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	report := d.report(models.Report{})
	told := d.events()

	for _, priority := range []*models.Priority{new(models.PriorityHigh), new(models.PriorityHigh), new(models.PriorityLow), nil, nil} {
		d.must(reports.SetPriority(d.Context(), report.ID, priority, d.omar.Ref()))
		if stored := d.stored(report); (stored.Priority == nil) != (priority == nil) || priority != nil && *stored.Priority != *priority {
			t.Errorf("the priority was stored as %v, want %v", stored.Priority, priority)
		}
	}

	var changes []string
	for _, line := range d.history(report) {
		if line.Action != models.ActionPriorityChanged || line.Actor != d.omar.Ref() {
			t.Errorf("the history has the line %+v", line)
		}
		changes = append(changes, line.Properties.V.From+">"+line.Properties.V.To)
	}
	if want := []string{">high", "high>low", "low>"}; !slices.Equal(changes, want) {
		t.Errorf("the history has the changes %v, want %v", changes, want)
	}
	if stored := d.stored(report); stored.ReporterActivityAt != nil {
		t.Error("the priority is news for the reporter")
	}
	told.AssertNothingDispatched()
}

func TestAnAssignmentIsStoredAndLogged(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	report := d.report(models.Report{})

	for _, assignee := range []models.UserRef{d.omar.Ref(), d.dana.Ref(), {}} {
		d.must(reports.Assign(d.Context(), report.ID, assignee, d.dana.Ref()))
		if stored := d.stored(report); stored.Assignee != assignee {
			t.Errorf("the report was given to %v, want %v", stored.Assignee, assignee)
		}
	}

	var lines []string
	for _, line := range d.history(report) {
		if line.Action != models.ActionAssigned || line.Actor != d.dana.Ref() {
			t.Errorf("the history has the line %+v", line)
		}
		properties, err := json.Marshal(line.Properties.V)
		d.must(err)
		lines = append(lines, string(properties))
	}
	want := []string{
		`{"assignee_type":"user","assignee_id":"` + d.omar.AuthIdentifier() + `"}`,
		`{"assignee_type":"user","assignee_id":"` + d.dana.AuthIdentifier() + `"}`,
		`{"assignee_type":null,"assignee_id":null}`,
	}
	if !slices.Equal(lines, want) {
		t.Errorf("the history says %v, want %v", lines, want)
	}
	d.AssertDatabaseHas("feedback_items", db.Values{"id": report.ID, "assignee_type": nil, "assignee_id": nil})
}

func TestACommentIsStoredWithItsFilesAndTold(t *testing.T) {
	t.Parallel()
	for name, internal := range map[string]bool{"a reply": false, "a note": true} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			d := newDesk(t, testapp.New(t))
			now := d.FreezeSecond().Now()
			report := d.report(models.Report{})
			told := d.events()

			comment := &models.Comment{
				ReportID:   report.ID,
				Author:     d.omar.Ref(),
				AuthorRole: models.RoleDeveloper,
				Body:       "Fixed in build 12",
				IsInternal: internal,
				Attachments: []models.Attachment{
					{Disk: "local", Path: "1/a.png", OriginalName: "a.png", MIME: new("image/png"), Size: 70},
				},
			}
			d.must(reports.AddComment(d.Context(), comment))

			d.AssertDatabaseHas("feedback_comments", db.Values{
				"id": comment.ID, "feedback_item_id": report.ID, "author_type": "user", "author_id": d.omar.AuthIdentifier(),
				"author_role": "developer", "body": "Fixed in build 12", "is_internal": internal,
			})
			d.AssertDatabaseHas("feedback_attachments", db.Values{
				"feedback_item_id": report.ID, "feedback_comment_id": comment.ID, "path": "1/a.png", "original_name": "a.png",
			})
			history := d.history(report)
			if len(history) != 1 || history[0].Action != models.ActionReplied || history[0].Actor != d.omar.Ref() || history[0].Properties.V.IsInternal != internal {
				t.Errorf("the history is %+v", history)
			}
			if at := d.stored(report).ReporterActivityAt; internal && at != nil || !internal && !same(at, &now) {
				t.Errorf("the reporter's last news is of %v", at)
			}
			want := []events.Replied{{ReportID: report.ID, CommentID: comment.ID, Internal: internal}}
			if got := told.Dispatched[events.Replied](); !slices.Equal(got, want) {
				t.Errorf("listeners heard %+v, want %+v", got, want)
			}
		})
	}
}

// Two replies at once are a deadlock on MySQL when the comment comes first, as it locks its report for the others.
func TestAReplyWritesItsReportFirst(t *testing.T) {
	t.Parallel()
	var written []string
	d := newDesk(t, testapp.New(t, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.QueryListener = func(_ context.Context, query db.ExecutedQuery) {
			words := strings.Fields(strings.NewReplacer(`"`, "", "`", "").Replace(query.SQL))
			if verb := strings.ToLower(words[0]); verb == "insert" || verb == "update" {
				written = append(written, strings.ToLower(strings.Join(words[:3], " ")))
			}
		}
	})))
	report := d.report(models.Report{})
	written = nil

	d.must(reports.AddComment(d.Context(), &models.Comment{ReportID: report.ID, Author: d.omar.Ref(), AuthorRole: models.RoleDeveloper}))

	want := []string{"update feedback_items set", "insert into feedback_comments", "insert into feedback_activities"}
	if !slices.Equal(written, want) {
		t.Errorf("it wrote %q, want %q", written, want)
	}
}

func TestAReportThatIsGone(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	told := d.events()
	ctx, omar := d.Context(), d.omar.Ref()

	for name, err := range map[string]error{
		"a move":        reports.ChangeStatus(ctx, 999999, reports.Move{To: models.StatusClosed}, omar),
		"a priority":    reports.SetPriority(ctx, 999999, new(models.PriorityLow), omar),
		"an assignment": reports.Assign(ctx, 999999, omar, omar),
		"a comment":     reports.AddComment(ctx, &models.Comment{ReportID: 999999, Author: omar, AuthorRole: models.RoleDeveloper}),
	} {
		if _, ok := errors.AsType[*db.NotFoundError](err); !ok {
			t.Errorf("%s gave %v, want a missing row", name, err)
		}
	}
	d.AssertDatabaseEmpty("feedback_comments").AssertDatabaseEmpty("feedback_activities")
	told.AssertNothingDispatched()
}

var errDeaf = errors.New("the listener failed")

func TestAListenerThatFails(t *testing.T) {
	t.Parallel()
	var heard []int64
	d := newDesk(t, testapp.New(t, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Listeners = []laravel.Listener{
			laravel.Listen(func(context.Context, events.Replied) error { return errDeaf }),
			laravel.Listen(func(_ context.Context, e events.StatusChanged) error {
				heard = append(heard, e.CommentID)

				return nil
			}),
		}
	})))
	report := d.report(models.Report{})
	reply := d.prepared(models.PreparedReply{ReportID: report.ID})

	// The comment and the end of the report are saved together, and two events tell about them.
	d.must(d.replies.Send(d.Context(), reply, reply.Fingerprint(), d.omar.Ref(), models.ViaBoard))

	d.AssertReported(errDeaf)
	if comment := d.Find[models.PreparedReply](reply.ID).CommentID; len(heard) != 1 || heard[0] != *comment {
		t.Errorf("the other listener heard of the comments %v, want %d", heard, *comment)
	}
}

func TestAChangeIsToldAfterItsBrowserHasGone(t *testing.T) {
	t.Parallel()
	told, stopped := false, false
	d := newDesk(t, testapp.New(t, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Listeners = []laravel.Listener{laravel.Listen(func(ctx context.Context, _ events.StatusChanged) error {
			told, stopped = true, ctx.Err() != nil

			return nil
		})}
	})))
	report := d.report(models.Report{})
	ctx, leave := context.WithCancel(d.Context())

	d.must(db.Transaction(ctx, func(ctx context.Context) error {
		d.must(db.AfterCommit(ctx, func(context.Context) error {
			leave()

			return nil
		}))

		return reports.ChangeStatus(ctx, report.ID, reports.Move{To: models.StatusInReview}, d.omar.Ref())
	}))

	if !told || stopped {
		t.Errorf("the listener was told: %v, and stopped: %v", told, stopped)
	}
}

func TestNothingIsToldOfAChangeThatIsUndone(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	report := d.report(models.Report{})
	told := d.events()

	err := db.Transaction(d.Context(), func(ctx context.Context) error {
		d.must(reports.ChangeStatus(ctx, report.ID, reports.Move{To: models.StatusInReview}, d.omar.Ref()))

		return errDeaf
	})

	if !errors.Is(err, errDeaf) || d.stored(report).Status != models.StatusNew {
		t.Errorf("the change was not undone: %v", err)
	}
	told.AssertNothingDispatched()
}

func TestLinkingAPullRequest(t *testing.T) {
	t.Parallel()
	d := newDesk(t, testapp.New(t))
	report := d.report(models.Report{Status: models.StatusInProgress, Priority: new(models.PriorityHigh), Assignee: d.dana.Ref()})
	bare := d.report(models.Report{})
	_, err := db.Table("feedback_items").WhereEq("id", report.ID).
		Update(d.Context(), db.Values{"external_refs": `{"pr_url":"https://git.test/1","ticket":{"number":3}}`})
	d.must(err)
	longest := "https://git.test/" + strings.Repeat("a", 2048-len("https://git.test/"))

	for _, address := range []string{
		"https://github.com/o/r/pull/2",
		"HTTPS://git.test:8443/o/r/-/merge_requests/5?tab=files#note_1",
		longest,
		strings.ReplaceAll(longest, "a", "é"),
	} {
		for _, id := range []int64{report.ID, bare.ID} {
			d.must(reports.LinkPullRequest(d.Context(), id, address))
			if refs := d.Find[models.Report](id).ExternalRefs; refs == nil || refs.V.PullRequest != address {
				t.Errorf("report %d has the references %v, want %s", id, refs, address)
			}
		}
	}

	for _, address := range []string{
		"", "javascript:alert(1)", "http://github.com/o/r/pull/1", "//github.com/o/r/pull/1", "/o/r/pull/1", "ftp://h/x",
		"https:///o/r", "https://", "https://:443/x", "https://github.com@evil.test/x", "https://github.com:443@evil.test/x",
		`https://github.com\@evil.test/x`, "https://github.com/o/r/pull/1\n", "\thttps://github.com/o/r/pull/1", longest + "a",
	} {
		if err := reports.LinkPullRequest(d.Context(), report.ID, address); !errors.Is(err, reports.ErrPullRequest) {
			t.Errorf("%q gave %v, want %v", address, err, reports.ErrPullRequest)
		}
	}

	stored := d.stored(report)
	if stored.Status != models.StatusInProgress || *stored.Priority != models.PriorityHigh || stored.Assignee != d.dana.Ref() {
		t.Errorf("the report was stored as %+v", stored)
	}
	kept, err := db.Table("feedback_items").WhereEq("id", report.ID).WhereEq("external_refs->ticket->number", 3).Exists(d.Context())
	d.must(err)
	if !kept {
		t.Error("the other references of the report are gone")
	}
	d.AssertDatabaseEmpty("feedback_activities")
}
