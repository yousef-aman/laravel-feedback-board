package handlers_test

import (
	"regexp"
	"strings"
	"testing"
	"time"

	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/str"
	"go.laravel.com/webtest"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// confidential is a report of Lena that has the word HIDDEN in everything that only developers may see.
type confidential struct {
	client     *laraveltest.Client
	lena, team *testapp.User
	report     models.Report
	reply      models.Comment // by Lena
}

func newConfidential(t *testing.T) confidential {
	t.Helper()
	client := testapp.New(t)
	client.TravelTo(noon)
	team := testapp.CreateUser(t, client, testapp.User{Name: "HIDDEN team", Email: "HIDDEN-team@example.test", IsDeveloper: true})
	yara := testapp.CreateUser(t, client, testapp.User{Name: "HIDDEN reporter", Email: "HIDDEN-reporter@example.test"})
	c := confidential{client: client, team: team, lena: testapp.CreateUser(t, client, testapp.User{Name: "Lena", Email: "lena@example.test"})}

	testapp.CreateReport(t, client, yara, models.Report{Title: "HIDDEN title", Description: new("HIDDEN description")})
	c.report = testapp.CreateReport(t, client, c.lena, models.Report{
		Status:        models.StatusResolved,
		ResolvedAt:    new(noon.Add(-3 * time.Hour)),
		ReporterName:  new("HIDDEN name of then"),
		ReporterEmail: new("HIDDEN-then@example.test"),
		Meta: new(db.NewJSON(models.Meta{
			URL:       "https://app.test/orders",
			UserAgent: "HIDDEN browser",
			Locale:    "HIDDEN locale",
			Context: &models.Context{
				Version: 1,
				Page: &models.PageContext{
					Path:    "/HIDDEN",
					Route:   &models.RouteContext{Name: "HIDDEN.route"},
					Handler: &models.HandlerContext{Kind: "function", File: "app/HIDDEN.go", Line: 12},
					Inertia: &models.InertiaContext{Component: "HIDDEN", File: "resources/js/HIDDEN.vue"},
				},
				App: &models.AppContext{Version: "HIDDEN version"},
			},
		})),
	})
	if err := model.Create(client.Context(), &models.Member{ReportID: c.report.ID, User: team.Ref()}); err != nil {
		t.Fatal(err)
	}
	c.write(t, "HIDDEN")
	shown := testapp.CreateComment(t, client, team, models.Comment{ReportID: c.report.ID, Body: "Try it again now."})
	createFile(t, client, models.Attachment{ReportID: c.report.ID, CommentID: &shown.ID, OriginalName: "after.png"})
	c.reply = testapp.CreateComment(t, client, c.lena, models.Comment{ReportID: c.report.ID, Body: "Thanks"})

	return c
}

// write is what developers and their agents do with the report among themselves.
func (c confidential) write(t *testing.T, word string) {
	t.Helper()
	ctx := c.client.Context()
	must := func(err error) {
		t.Helper()
		if err != nil {
			t.Fatal(err)
		}
	}

	set(t, c.client, c.report, db.Values{
		"project":       word + " project",
		"priority":      models.PriorityUrgent,
		"assignee":      c.team.Ref(),
		"external_refs": db.NewJSON(models.ExternalRefs{PullRequest: "https://git.test/" + word + "/pull/7"}),
	})
	must(reports.AddComment(ctx, &models.Comment{
		ReportID:   c.report.ID,
		Author:     c.team.Ref(),
		AuthorRole: models.RoleDeveloper,
		Body:       word + " note",
		IsInternal: true,
		Attachments: []models.Attachment{
			{Disk: "local", Path: word + "/file.png", OriginalName: word + "-file.png", MIME: new("image/png"), Size: 9},
		},
	}))
	must(reports.AddComment(ctx, &models.Comment{ReportID: c.report.ID, AuthorRole: models.RoleAI, Body: word + " agent note", IsInternal: true}))
	must(model.Create(ctx, &models.Activity{
		ReportID:   c.report.ID,
		Actor:      c.team.Ref(),
		Action:     models.ActionPriorityChanged,
		Properties: new(db.NewJSON(models.ActivityProperties{To: word})),
	}))
	label, err := reports.AddLabel(ctx, word+" label", models.ColorRed)
	must(err)
	must(reports.PutLabel(ctx, c.report.ID, label.ID))
	must(reports.SetDueDate(ctx, c.report.ID, &date.Date{Year: 2026, Month: 11, Day: 5}, c.team.Ref()))
	must(reports.AddChecklist(ctx, c.report.ID, word+" checklist"))
	must(model.Create(ctx, &models.Task{ChecklistID: c.checklist(t), Text: word + " task"}))
	key := &models.AgentKey{Owner: c.team.Ref(), Name: word + " laptop", KeyHash: str.Random(64), Level: models.LevelSend}
	must(model.Create(ctx, key))
	must(model.Create(ctx, &models.PreparedReply{
		ReportID:     c.report.ID,
		State:        models.ReplyApproved,
		Outcome:      models.StatusResolved,
		Body:         word + " prepared reply",
		AgentKeyID:   &key.ID,
		AgentKeyName: key.Name,
		PreparedBy:   c.team.Ref(),
		ApprovedBy:   c.team.Ref(),
		ApprovedVia:  new(models.ViaBoard),
		ApprovedAt:   &noon,
		ImageDisk:    new("local"),
		ImagePath:    new(word + "/fix.png"),
		ImageName:    new(word + "-fix.png"),
		ImageMIME:    new("image/png"),
		ImageSize:    new(int64(9)),
	}))
}

// checklist is the newest one of the report.
func (c confidential) checklist(t *testing.T) int64 {
	t.Helper()
	id, err := model.Query[models.Checklist]().WhereEq("feedback_item_id", c.report.ID).Max[int64](c.client.Context(), "id")
	if err != nil {
		t.Fatal(err)
	}

	return id
}

var developersOnly = regexp.MustCompile("priority|assignee|internal|reporter_|author|actor|context|external|prepared|agent|meta|project|labels|due_on|member|task|checklist")

// keysOf leaves out the texts of the screens, which are the same for all.
func keysOf(value any) []string {
	var keys []string
	switch value := value.(type) {
	case map[string]any:
		for key, inner := range value {
			keys = append(keys, key)
			if key != "strings" {
				keys = append(keys, keysOf(inner)...)
			}
		}
	case []any:
		for _, inner := range value {
			keys = append(keys, keysOf(inner)...)
		}
	}

	return keys
}

func TestAReporterIsToldNothingOfTheDevelopers(t *testing.T) {
	t.Parallel()
	document := func(t *testing.T, page *webtest.Response) string { return testapp.Document(t, page.AssertOK()) }

	for name, ask := range map[string]func(t *testing.T, lena *laraveltest.Client, c confidential) string{
		"the document of the button": func(_ *testing.T, lena *laraveltest.Client, _ confidential) string {
			return lena.GetJSON(configPath).AssertOK().Body
		},
		"the button in a page": func(t *testing.T, lena *laraveltest.Client, _ confidential) string {
			return document(t, lena.Get("/"))
		},
		"the screen in a page": func(t *testing.T, lena *laraveltest.Client, _ confidential) string {
			return document(t, lena.Get(myReportsPath))
		},
		"a new report": func(_ *testing.T, lena *laraveltest.Client, _ confidential) string {
			return lena.PostJSON(reportsPath, body(nil)).AssertCreated().Body
		},
		"the list": func(_ *testing.T, lena *laraveltest.Client, _ confidential) string {
			return lena.GetJSON(reportsPath).AssertOK().Body
		},
		"a report": func(_ *testing.T, lena *laraveltest.Client, c confidential) string {
			return lena.GetJSON(reportPath(c.report)).AssertOK().Body
		},
		"a file for a report": func(_ *testing.T, lena *laraveltest.Client, c confidential) string {
			return upload(lena, c.report, screenshot("a.png")).AssertCreated().Body
		},
		"a reply": func(_ *testing.T, lena *laraveltest.Client, c confidential) string {
			return lena.PostJSON(repliesPath(c.report), map[string]any{"body": "Hello"}).AssertCreated().Body
		},
		"an answer": func(_ *testing.T, lena *laraveltest.Client, c confidential) string {
			return answer(lena, c.report, map[string]any{"fixed": false, "note": "No", "asked_at": askedAt}).AssertOK().Body
		},
		"a late answer": func(_ *testing.T, lena *laraveltest.Client, c confidential) string {
			return answer(lena, c.report, map[string]any{"fixed": true, "asked_at": "2026-10-30T09:00:00Z"}).AssertConflict().Body
		},
		"an edited report": func(_ *testing.T, lena *laraveltest.Client, c confidential) string {
			return editReport(lena, c.report, nil).AssertOK().Body
		},
		"an edited comment": func(_ *testing.T, lena *laraveltest.Client, c confidential) string {
			return editComment(lena, c.reply, nil).AssertOK().Body
		},
		"an edit from an old window": func(_ *testing.T, lena *laraveltest.Client, c confidential) string {
			return editReport(lena, c.report, map[string]any{"edited_at": askedAt}).AssertConflict().Body
		},
		"an image for a comment": func(_ *testing.T, lena *laraveltest.Client, c confidential) string {
			return uploadForComment(lena, c.reply, screenshot("a.png")).AssertCreated().Body
		},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			c := newConfidential(t)

			told := ask(t, c.client.ActingAs(c.lena), c)

			if strings.Contains(told, "HIDDEN") || strings.Contains(told, "urgent") || strings.Contains(told, "2026-11-05") {
				t.Errorf("it tells what is hidden:\n%s", told)
			}
			var document any
			decode(t, told, &document)
			keys := keysOf(document)
			if len(keys) == 0 {
				t.Fatalf("it has no fields:\n%s", told)
			}
			for _, key := range keys {
				if developersOnly.MatchString(key) {
					t.Errorf("it has the field %s", key)
				}
			}
		})
	}
}

func TestNothingInternalShowsInMyReports(t *testing.T) {
	t.Parallel()
	c := newConfidential(t)
	lena := c.client.ActingAs(c.lena)
	list := func() string { return lena.GetJSON(reportsPath).AssertOK().Body }
	open := func() string { return lena.GetJSON(reportPath(c.report)).AssertOK().Body }

	open()
	listed, opened := list(), open()
	c.client.Travel(time.Minute)
	c.write(t, "MORE")

	if got := list(); got != listed {
		t.Errorf("the list went from\n%s\nto\n%s", listed, got)
	}
	if got := open(); got != opened {
		t.Errorf("the report went from\n%s\nto\n%s", opened, got)
	}
}
