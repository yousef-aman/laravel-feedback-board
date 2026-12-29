package handlers_test

import (
	"context"
	"fmt"
	"slices"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// logged is an activity of Omar with the properties as the table holds them.
func (d desk) logged(report models.Report, action models.Action, properties string, change db.Values) int64 {
	d.t.Helper()
	row := db.Values{
		"feedback_item_id": report.ID, "action": action, "created_at": d.Now(),
		"actor_type": "user", "actor_id": d.omar.AuthIdentifier(), "properties": nil,
	}
	if properties != "" {
		row["properties"] = properties
	}
	for name, value := range change {
		row[name] = value
	}
	id, err := db.Table("feedback_activities").InsertGetID(d.Context(), row)
	if err != nil {
		d.t.Fatal(err)
	}

	return id
}

func TestTheFeedOfAReport(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	desk.TravelTo(noon)
	report := desk.report(models.Report{})
	created := desk.logged(report, models.ActionCreated, "", nil)
	first := desk.comment(desk.lena, models.Comment{ReportID: report.ID})
	desk.Travel(300 * time.Millisecond) // the screens show seconds
	second := desk.comment(desk.dana, models.Comment{ReportID: report.ID, IsInternal: true})
	desk.logged(report, models.ActionReplied, "", nil)
	desk.Travel(time.Minute)
	low := desk.logged(report, models.ActionPriorityChanged, `{"from": null, "to": "low"}`, nil)
	high := desk.logged(report, models.ActionPriorityChanged, `{"from": "low", "to": "high"}`, nil)

	var got []string
	for _, entry := range desk.open(desk.omar, report).Feed {
		got = append(got, fmt.Sprint(entry.Kind, entry.ID))
	}
	want := []string{
		fmt.Sprint("activity", high), fmt.Sprint("activity", low),
		fmt.Sprint("comment", second.ID), fmt.Sprint("comment", first.ID), fmt.Sprint("activity", created),
	}
	if !slices.Equal(got, want) {
		t.Errorf("the feed has %v, want %v", got, want)
	}
}

func TestWhatTheFeedSaysOfAnActivity(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	desk.TravelTo(noon)
	omar, dana := desk.omar.ID, desk.dana.ID
	for name, test := range map[string]struct {
		action     models.Action
		properties string
		row        db.Values
		want       map[string]any
	}{
		"a new report":                    {models.ActionCreated, "", db.Values{"to_status": "new"}, nil},
		"a move":                          {models.ActionStatusChanged, "", db.Values{"from_status": "new", "to_status": "closed"}, map[string]any{"from": "new", "to": "closed"}},
		"a move from nowhere":             {models.ActionStatusChanged, "", db.Values{"to_status": "closed"}, map[string]any{"to": "closed"}},
		"a priority":                      {models.ActionPriorityChanged, `{"from": "low", "to": "high"}`, nil, map[string]any{"to": "high"}},
		"no priority":                     {models.ActionPriorityChanged, `{"from": "low", "to": null}`, nil, nil},
		"a type":                          {models.ActionTypeChanged, `{"from": "bug", "to": "feature"}`, nil, map[string]any{"to": "feature"}},
		"a fix that helped":               {models.ActionReporterConfirmed, "", nil, nil},
		"a fix that did not":              {models.ActionReporterReopened, `{"comment_id": 4}`, nil, nil},
		"assigned":                        {models.ActionAssigned, fmt.Sprintf(`{"assignee_id": "%d", "assignee_type": "user"}`, dana), nil, map[string]any{"assignee": "Dana"}},
		"assigned, the key as a number":   {models.ActionAssigned, fmt.Sprintf(`{"assignee_id": %d, "assignee_type": "user"}`, dana), nil, map[string]any{"assignee": "Dana"}},
		"assigned to someone who is gone": {models.ActionAssigned, `{"assignee_id": 0, "assignee_type": "user"}`, nil, map[string]any{"assignee": "#0"}},
		"assigned to nobody":              {models.ActionAssigned, `{"assignee_id": null, "assignee_type": null}`, nil, map[string]any{"action": "unassigned"}},
		"assigned, long ago":              {models.ActionAssigned, "", nil, nil},
		"taken, with the key alone":       {models.ActionAssigned, fmt.Sprintf(`{"assignee_id": %d}`, omar), nil, map[string]any{"assignee": "Omar"}},
		"assigned, with the key alone":    {models.ActionAssigned, fmt.Sprintf(`{"assignee_id": %d}`, dana), nil, map[string]any{"assignee": fmt.Sprintf("#%d", dana)}},
		"a due date":                      {models.ActionDueChanged, `{"from": null, "to": "2026-11-05"}`, nil, map[string]any{"to": "2026-11-05"}},
		"no due date":                     {models.ActionDueChanged, `{"from": "2026-11-05", "to": null}`, nil, nil},
		"a member":                        {models.ActionMemberAdded, fmt.Sprintf(`{"assignee_id": "%d", "assignee_type": "user"}`, dana), nil, map[string]any{"assignee": "Dana"}},
		"a member who is gone":            {models.ActionMemberRemoved, `{"assignee_id": 0, "assignee_type": "user"}`, nil, map[string]any{"assignee": "#0"}},
		"by nobody":                       {models.ActionCreated, "", db.Values{"actor_type": nil, "actor_id": nil}, map[string]any{"actor": nil}},
	} {
		t.Run(name, func(t *testing.T) {
			report := desk.report(models.Report{})
			want := map[string]any{
				"kind": "activity", "id": desk.logged(report, test.action, test.properties, test.row), "action": test.action, "actor": "Omar",
				"from": nil, "to": nil, "assignee": nil, "created_at": "2026-10-31T12:00:00+00:00",
			}
			for name, value := range test.want {
				want[name] = value
			}

			desk.ActingAs(desk.omar).GetJSON(developerPath(report)).AssertOK().AssertJSONPath("data.feed", []any{want})
		})
	}
}

func TestWhoWroteAComment(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	named := desk.report(models.Report{ReporterName: new("Rania"), ReporterEmail: new("rania@example.test")})
	unnamed := desk.report(models.Report{ReporterEmail: new("rania@example.test")})
	byNobody := func(report models.Report, role models.Role) string {
		t.Helper()
		desk.comment(nil, models.Comment{ReportID: report.ID, AuthorRole: role})

		return textOf(desk.open(desk.omar, report).Feed[0].Name)
	}

	for role, want := range map[models.Role]string{models.RoleAI: "", models.RoleDeveloper: "", models.RoleReporter: "Rania"} {
		if got := byNobody(named, role); got != want {
			t.Errorf("a comment of the role %s is of %q, want %q", role, got, want)
		}
	}
	if got := byNobody(unnamed, models.RoleReporter); got != "rania@example.test" {
		t.Errorf("a comment of the reporter is of %q, want their address", got)
	}
	desk.comment(desk.lena, models.Comment{ReportID: named.ID})
	if got := textOf(desk.open(desk.omar, named).Feed[0].Name); got != "Lena" {
		t.Errorf("a comment of Lena is of %q", got)
	}
}

func TestWhereAReportWasSentFrom(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	type detail struct{ Field, Value, Href string }
	for name, test := range map[string]struct {
		meta string
		want []detail
	}{
		"everything": {`{
			"url": "https://app.test/orders/7", "user_agent": "Mozilla/5.0", "locale": "ar",
			"context": {
				"page": {
					"route": {"name": "orders.show", "uri": "orders/{order}"},
					"handler": {"file": "handlers/orders.go", "line": 12, "class": "Orders", "method": "Show"},
					"inertia": {"component": "orders/show", "file": "resources/js/pages/orders/show.tsx"}
				},
				"app": {"version": "4f2a9c1"}
			}
		}`, []detail{
			{"page_url", "https://app.test/orders/7", "https://app.test/orders/7"}, {"browser", "Mozilla/5.0", ""}, {"locale", "ar", ""},
			{"route", "orders.show", ""}, {"code", "handlers/orders.go:12", ""},
			{"frontend_file", "resources/js/pages/orders/show.tsx", ""}, {"app_version", "4f2a9c1", ""},
		}},
		"a route without a name":   {`{"context": {"page": {"route": {"uri": "orders/{order}"}}}}`, []detail{{"route", "orders/{order}", ""}}},
		"a handler without a line": {`{"context": {"page": {"handler": {"file": "handlers/orders.go"}}}}`, []detail{{"code", "handlers/orders.go", ""}}},
		"a method without a file":  {`{"context": {"page": {"handler": {"class": "Orders", "method": "Show"}}}}`, []detail{{"code", "Orders@Show", ""}}},
		"a class alone":            {`{"context": {"page": {"handler": {"class": "Orders"}}}}`, []detail{{"code", "Orders", ""}}},
		"a script as an address":   {`{"url": "javascript:alert(1)"}`, []detail{{"page_url", "javascript:alert(1)", ""}}},
		"a path":                   {`{"url": "/orders/7"}`, []detail{{"page_url", "/orders/7", ""}}},
		"blanks":                   {`{"url": " ", "user_agent": "", "locale": null, "context": {"page": {"handler": {}}}}`, nil},
		"nothing":                  {`[]`, nil},
	} {
		t.Run(name, func(t *testing.T) {
			report := desk.report(models.Report{})
			if _, err := db.Table("feedback_items").WhereEq("id", report.ID).Update(desk.Context(), db.Values{"meta": test.meta}); err != nil {
				t.Fatal(err)
			}

			var got []detail
			for _, row := range desk.open(desk.omar, report).Context {
				got = append(got, detail{row.Field, row.Value, textOf(row.Href)})
			}
			if !slices.Equal(got, test.want) {
				t.Errorf("the context is %+v, want %+v", got, test.want)
			}
		})
	}
}

func TestThePullRequestOfAReport(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	for address, want := range map[string]string{
		"https://github.com/acme/app/pull/7": "https://github.com/acme/app/pull/7",
		"javascript:alert(1)":                "",
		"//evil.test":                        "",
	} {
		report := desk.report(models.Report{ExternalRefs: new(db.NewJSON(models.ExternalRefs{PullRequest: address}))})
		if got := textOf(desk.open(desk.omar, report).PullRequest); got != want {
			t.Errorf("the pull request %s is shown as %q, want %q", address, got, want)
		}
	}
	if got := desk.open(desk.omar, desk.report(models.Report{})).PullRequest; got != nil {
		t.Errorf("a report without a pull request has %s", *got)
	}
}

func TestWhoApprovedAPreparedReply(t *testing.T) {
	t.Parallel()
	desk := newDesk(t, withOutcomes())
	report := desk.report(models.Report{})
	reply := desk.prepared(models.PreparedReply{ReportID: report.ID, State: models.ReplyApproved, ApprovedBy: desk.omar.Ref(), Outcome: models.StatusDeclined})

	shown := desk.open(desk.omar, report).Prepared
	if textOf(shown.WrittenBy.Name) != "Dana" || shown.WrittenBy.Key != "Laptop" || textOf(shown.ApprovedBy) != "Omar" || shown.Outcome != models.StatusDeclined {
		t.Errorf("the reply is %+v, want one of Dana's key that Omar approved", shown)
	}
	gone := models.UserRef{Type: "user", ID: "0"}
	if err := model.Update(desk.Context(), &reply, db.Values{"approved_by": gone, "prepared_by": gone}); err != nil {
		t.Fatal(err)
	}
	if shown := desk.open(desk.omar, report).Prepared; textOf(shown.WrittenBy.Name) != "#0" || shown.ApprovedBy != nil {
		t.Errorf("the reply is %+v, want a writer without a name, and nobody who approved it", shown)
	}
}

func TestACommentThatLandsWhileADeveloperReadsStaysUnread(t *testing.T) {
	t.Parallel()
	var land func()
	desk := newDesk(t, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.QueryListener = func(_ context.Context, query db.ExecutedQuery) {
			if work := land; work != nil && strings.Contains(query.SQL, "feedback_comments") {
				land = nil
				work()
			}
		}
	}))
	desk.TravelTo(noon)
	report := desk.report(models.Report{})
	land = func() {
		desk.Travel(time.Second)
		desk.comment(desk.lena, models.Comment{ReportID: report.ID})
	}

	if opened := desk.open(desk.omar, report); len(opened.Feed) != 0 {
		t.Errorf("the report has the feed %+v, want nothing yet", opened.Feed)
	}
	if got := desk.card(desk.omar, report).News.Unread; got != 1 {
		t.Errorf("the card has %d unread, want 1", got)
	}
}

func TestAReportOnTheBoardTakesTheSameQueriesForEveryLength(t *testing.T) {
	t.Parallel()
	var queries atomic.Int64
	desk := newDesk(t, withOutcomes(), counting(&queries))
	report := desk.report(models.Report{Assignee: desk.dana.Ref()})
	add := func(times int) {
		for range times {
			comment := desk.comment(desk.dana, models.Comment{ReportID: report.ID})
			desk.comment(desk.lena, models.Comment{ReportID: report.ID})
			desk.prepared(models.PreparedReply{ReportID: report.ID, State: models.ReplySent, CommentID: &comment.ID})
			createFile(t, desk.Client, models.Attachment{ReportID: report.ID, CommentID: &comment.ID, OriginalName: "a.png", MIME: new("image/png")})
			desk.logged(report, models.ActionAssigned, fmt.Sprintf(`{"assignee_id": %d, "assignee_type": "user"}`, desk.dana.ID), nil)
			desk.plan(report, testapp.CreateUser(t, desk.Client, testapp.User{IsDeveloper: true}))
		}
	}
	opened := func(times int) int64 {
		before := queries.Load()
		feed := desk.open(desk.omar, report).Feed
		var fromAgents int
		for _, entry := range feed {
			if entry.WrittenBy != nil {
				fromAgents++
			}
		}
		if len(feed) != 3*times || fromAgents != times {
			t.Errorf("the feed has %d entries, %d of them from agents, want %d and %d", len(feed), fromAgents, 3*times, times)
		}

		return queries.Load() - before
	}

	desk.prepared(models.PreparedReply{ReportID: report.ID})
	add(3)
	three := opened(3)
	add(9)
	if twelve := opened(12); twelve != three {
		t.Errorf("a feed of 36 took %d queries, and one of nine took %d", twelve, three)
	}
}
