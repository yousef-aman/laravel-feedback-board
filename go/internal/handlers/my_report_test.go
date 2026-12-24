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

func reportPath(report models.Report) string {
	return fmt.Sprintf("%s/%d", reportsPath, report.ID)
}

type file struct{ ID int64 }

// reporterReport has the fields that the tests look at. The recorded answers have them all.
type reporterReport struct {
	ID          int64
	Description *string
	Status      models.Status
	PageURL     *string `json:"page_url"`
	ClosedAt    *string `json:"closed_at"`
	Attachments []file
	Comments    []struct {
		ID          int64
		Role        models.Role
		Mine        bool
		Body        string
		Attachments []file
	}
	AskedAt    *string `json:"asked_at"`
	Confirmed  bool
	ReadBefore string `json:"read_before"`
}

func textOf(text *string) string {
	if text == nil {
		return ""
	}

	return *text
}

func openReport(t *testing.T, client *laraveltest.Client, report models.Report) reporterReport {
	t.Helper()
	var opened struct{ Data reporterReport }
	decode(t, client.GetJSON(reportPath(report)).AssertOK().Body, &opened)

	return opened.Data
}

func TestOpeningAReportMarksItRead(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	client.TravelTo(noon)
	lena := testapp.CreateUser(t, client, testapp.User{})
	created := noon.Add(-27 * time.Hour)
	report := testapp.CreateReport(t, client, lena, models.Report{CreatedAt: created, UpdatedAt: created})
	other := testapp.CreateReport(t, client, lena, models.Report{})

	if got := openReport(t, client.ActingAs(lena), report).ReadBefore; got != "2026-10-30T09:00:00+00:00" {
		t.Errorf("it was read before at %s, want the moment it was created", got)
	}
	client.Travel(5 * time.Minute)
	if got := openReport(t, client.ActingAs(lena), report).ReadBefore; got != "2026-10-31T12:00:00+00:00" {
		t.Errorf("it was read before at %s, want the first visit", got)
	}

	stored := client.Find[models.Report](report.ID)
	if want := noon.Add(5 * time.Minute); stored.ReporterReadAt == nil || !stored.ReporterReadAt.Equal(want) || !stored.UpdatedAt.Equal(created) {
		t.Errorf("it was read at %v and changed at %v, want %v and %v", stored.ReporterReadAt, stored.UpdatedAt, want, created)
	}
	client.AssertDatabaseHas("feedback_items", map[string]any{"id": other.ID, "reporter_read_at": nil})
	client.AssertDatabaseEmpty("feedback_reads")
}

func TestAReplyThatLandsWhileTheReportIsReadStaysUnread(t *testing.T) {
	t.Parallel()
	var land func()
	client := testapp.New(t, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.QueryListener = func(_ context.Context, query db.ExecutedQuery) {
			if work := land; work != nil && strings.Contains(query.SQL, "feedback_comments") {
				land = nil
				work()
			}
		}
	}))
	client.TravelTo(noon)
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	land = func() {
		client.Travel(time.Second)
		testapp.CreateComment(t, client, nil, models.Comment{ReportID: report.ID, AuthorRole: models.RoleAI})
	}

	if opened := openReport(t, client.ActingAs(lena), report); len(opened.Comments) != 0 {
		t.Errorf("the report has the comments %+v, want none yet", opened.Comments)
	}
	if got, want := myReports(t, client.ActingAs(lena)), []reportRow{{ID: report.ID, Replies: 1, Unread: 1}}; !slices.Equal(got, want) {
		t.Errorf("the list has %+v, want %+v", got, want)
	}
}

func TestTheConversationOfAReport(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	client.TravelTo(noon)
	lena := testapp.CreateUser(t, client, testapp.User{})
	omar := testapp.CreateUser(t, client, testapp.User{Email: "omar@example.test", IsDeveloper: true})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	other := testapp.CreateReport(t, client, lena, models.Report{})
	comment := func(author *testapp.User, minutesAgo int, comment models.Comment) models.Comment {
		comment.ReportID, comment.CreatedAt = report.ID, noon.Add(time.Duration(-minutesAgo)*time.Minute)

		return testapp.CreateComment(t, client, author, comment)
	}
	image := func(comment *int64, name string) int64 {
		return createFile(t, client, models.Attachment{ReportID: report.ID, CommentID: comment, OriginalName: name}).ID
	}
	mine := comment(lena, 5, models.Comment{})
	theirs := comment(omar, 9, models.Comment{})
	sameMoment := comment(omar, 5, models.Comment{})
	note := comment(omar, 4, models.Comment{IsInternal: true})
	agent := comment(nil, 1, models.Comment{AuthorRole: models.RoleAI})
	comment(nil, 1, models.Comment{AuthorRole: models.RoleAI, IsInternal: true})
	testapp.CreateComment(t, client, omar, models.Comment{ReportID: other.ID})
	own := []file{{image(nil, "a.png")}, {image(nil, "b.png")}}
	sent := []file{{image(&theirs.ID, "c.png")}, {image(&theirs.ID, "d.png")}}
	image(&note.ID, "e.png")

	opened := openReport(t, client.ActingAs(lena), report)

	if !slices.Equal(opened.Attachments, own) {
		t.Errorf("the report has the files %v, want %v", opened.Attachments, own)
	}
	var got []string
	for _, comment := range opened.Comments {
		got = append(got, fmt.Sprint(comment.ID, comment.Role, comment.Mine, comment.Attachments))
	}
	want := []string{
		fmt.Sprint(theirs.ID, models.RoleDeveloper, false, sent),
		fmt.Sprint(mine.ID, models.RoleReporter, true, []file{}),
		fmt.Sprint(sameMoment.ID, models.RoleDeveloper, false, []file{}),
		fmt.Sprint(agent.ID, models.RoleAI, false, []file{}),
	}
	if !slices.Equal(got, want) {
		t.Errorf("the conversation is\n%v\nwant\n%v", got, want)
	}
}

func TestADeveloperReadsTheirOwnReportAsAReporter(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	omar := testapp.CreateUser(t, client, testapp.User{IsDeveloper: true})
	report := testapp.CreateReport(t, client, omar, models.Report{})
	testapp.CreateComment(t, client, omar, models.Comment{ReportID: report.ID, IsInternal: true})
	answer := testapp.CreateComment(t, client, omar, models.Comment{ReportID: report.ID})

	comments := openReport(t, client.ActingAs(omar), report).Comments
	if len(comments) != 1 || comments[0].ID != answer.ID || comments[0].Role != models.RoleDeveloper || !comments[0].Mine {
		t.Errorf("the report has the comments %+v, want the answer alone", comments)
	}
}

func TestTheQuestionWhetherTheProblemIsFixed(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	client.TravelTo(noon)
	lena := testapp.CreateUser(t, client, testapp.User{})
	days := func(ago int) *time.Time { return new(noon.AddDate(0, 0, -ago)) }

	for name, test := range map[string]struct {
		report    models.Report
		asked     bool
		confirmed bool
	}{
		"resolved yesterday":      {models.Report{Status: models.StatusResolved, ResolvedAt: days(1)}, true, false},
		"resolved two weeks ago":  {models.Report{Status: models.StatusResolved, ResolvedAt: days(14)}, false, false},
		"resolved, but not when":  {models.Report{Status: models.StatusResolved}, false, false},
		"closed after it was":     {models.Report{Status: models.StatusClosed, ResolvedAt: days(1)}, false, false},
		"the reporter said yes":   {models.Report{Status: models.StatusResolved, ResolvedAt: days(1), ReporterAnswer: new(models.AnswerFixed)}, false, true},
		"the reporter said no":    {models.Report{Status: models.StatusInReview, ReporterAnswer: new(models.AnswerNotFixed)}, false, false},
		"nobody has resolved it":  {models.Report{Status: models.StatusInProgress}, false, false},
		"closed, after a yes":     {models.Report{Status: models.StatusClosed, ResolvedAt: days(1), ReporterAnswer: new(models.AnswerFixed)}, false, true},
		"resolved a moment later": {models.Report{Status: models.StatusResolved, ResolvedAt: new(days(14).Add(time.Second))}, true, false},
	} {
		var want string
		if test.asked {
			want = test.report.ResolvedAt.Format("2006-01-02T15:04:05+00:00")
		}
		opened := openReport(t, client.ActingAs(lena), testapp.CreateReport(t, client, lena, test.report))
		if got := textOf(opened.AskedAt); got != want || opened.Confirmed != test.confirmed {
			t.Errorf("%s: asked about %q and confirmed %t, want %q and %t", name, got, opened.Confirmed, want, test.confirmed)
		}
	}
}

func TestWhenAReportWasClosed(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	client.TravelTo(noon)
	lena := testapp.CreateUser(t, client, testapp.User{})
	for status, want := range map[models.Status]string{
		models.StatusClosed:   "2026-10-31T10:00:00+00:00",
		models.StatusDeclined: "2026-10-31T10:00:00+00:00",
		models.StatusResolved: "",
	} {
		report := testapp.CreateReport(t, client, lena, models.Report{Status: status, ResolvedAt: &noon})
		for _, line := range []models.Activity{
			{Action: models.ActionStatusChanged, CreatedAt: noon.Add(-2 * time.Hour)},
			{Action: models.ActionStatusChanged, CreatedAt: noon.Add(-3 * time.Hour)},
			{Action: models.ActionReplied, CreatedAt: noon.Add(-time.Hour)},
		} {
			line.ReportID = report.ID
			if err := model.Create(client.Context(), &line); err != nil {
				t.Fatal(err)
			}
		}

		if got := textOf(openReport(t, client.ActingAs(lena), report).ClosedAt); got != want {
			t.Errorf("%s: closed at %q, want %q", status, got, want)
		}
	}
	if closed := openReport(t, client.ActingAs(lena), testapp.CreateReport(t, client, lena, models.Report{Status: models.StatusClosed})).ClosedAt; closed != nil {
		t.Errorf("a report without a history was closed at %s", *closed)
	}
}

func TestAnEmptyTextOfAReportIsNone(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	blank := testapp.CreateReport(t, client, lena, models.Report{Description: new(" \n "), Meta: new(db.NewJSON(models.Meta{URL: " "}))})

	if opened := openReport(t, client.ActingAs(lena), blank); opened.Description != nil || opened.PageURL != nil {
		t.Errorf("the report was shown as %+v, want no description and no page", opened)
	}
}

func TestAReportTakesTheSameQueriesForEveryLength(t *testing.T) {
	t.Parallel()
	var queries atomic.Int64
	client := testapp.New(t, counting(&queries))
	lena := testapp.CreateUser(t, client, testapp.User{})
	report := testapp.CreateReport(t, client, lena, models.Report{})
	add := func(comments int) {
		for range comments {
			comment := testapp.CreateComment(t, client, nil, models.Comment{ReportID: report.ID, AuthorRole: models.RoleAI})
			createFile(t, client, models.Attachment{ReportID: report.ID, CommentID: &comment.ID, OriginalName: "a.png"})
			createFile(t, client, models.Attachment{ReportID: report.ID, OriginalName: "b.png"})
		}
	}
	opened := func(comments int) int64 {
		before := queries.Load()
		if got := openReport(t, client.ActingAs(lena), report); len(got.Comments) != comments {
			t.Errorf("the report has %d comments, want %d", len(got.Comments), comments)
		}

		return queries.Load() - before
	}

	add(3)
	three := opened(3)
	add(9)
	if twelve := opened(12); twelve != three {
		t.Errorf("twelve comments took %d queries, and three took %d", twelve, three)
	}
}
