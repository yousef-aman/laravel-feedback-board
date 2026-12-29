package handlers_test

import (
	"fmt"
	"slices"
	"sync/atomic"
	"testing"
	"time"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func TestAnEmptyBoard(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)

	desk.ActingAs(desk.omar).GetJSON(developersPath).AssertOK().AssertExactJSON(map[string]any{"data": map[string]any{
		"reports": []any{},
		"labels":  []any{},
		"numbers": map[string]any{"median": nil, "resolved": 0, "by_agent": nil, "confirmed": 0, "not_yet": 0},
	}})
}

func TestTheBoardHasTheNewestReportFirst(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	add := func(created time.Time, status models.Status) int64 {
		return desk.report(models.Report{CreatedAt: created, Status: status}).ID
	}
	newest := add(noon, models.StatusClosed)
	oldest := add(noon.Add(-time.Hour), models.StatusNew)
	first := add(noon.Add(-time.Minute), models.StatusNew)
	second := add(noon.Add(-time.Minute), models.StatusResolved)

	var got []int64
	for _, card := range desk.board(desk.omar).Reports {
		got = append(got, card.ID)
	}
	if want := []int64{newest, second, first, oldest}; !slices.Equal(got, want) {
		t.Errorf("the board has %v, want %v", got, want)
	}
}

func TestTheCoverOfAReport(t *testing.T) {
	t.Parallel()
	image := func(name string) models.Attachment {
		return models.Attachment{OriginalName: name, MIME: new("image/png")}
	}
	inComment := models.Attachment{OriginalName: "reply.png", MIME: new("image/png"), CommentID: new(int64)}
	for name, test := range map[string]struct {
		files []models.Attachment
		cover string
	}{
		"the first image":               {[]models.Attachment{{OriginalName: "log.txt", MIME: new("text/plain")}, image("a.png"), image("b.png")}, "a.png"},
		"none without an image":         {[]models.Attachment{{OriginalName: "log.txt", MIME: new("text/plain")}, {OriginalName: "old.png"}}, ""},
		"none from a comment":           {[]models.Attachment{inComment}, ""},
		"its own after a comment's":     {[]models.Attachment{inComment, image("a.png")}, "a.png"},
		"none that is only downloaded":  {[]models.Attachment{image("page.html"), image("a.png")}, ""},
		"none that could hold a script": {[]models.Attachment{{OriginalName: "logo.svg", MIME: new("image/svg+xml")}}, ""},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			desk := newDesk(t)
			report := desk.report(models.Report{})
			comment := desk.comment(desk.lena, models.Comment{ReportID: report.ID})
			var want *file
			for _, attachment := range test.files {
				attachment.ReportID = report.ID
				if attachment.CommentID != nil {
					attachment.CommentID = &comment.ID
				}
				if stored := createFile(t, desk.Client, attachment); stored.OriginalName == test.cover {
					want = &file{stored.ID}
				}
			}

			card, opened := desk.card(desk.omar, report), desk.open(desk.omar, report)
			for where, got := range map[string]*file{"card": card.Cover, "report": opened.Cover} {
				if (got == nil) != (want == nil) || got != nil && *got != *want {
					t.Errorf("the %s has the cover %v, want %v", where, got, want)
				}
			}
			if card.Attachments != len(test.files) || len(opened.Attachments) != len(test.files) {
				t.Errorf("the card counts %d files and the report has %v, want %d", card.Attachments, opened.Attachments, len(test.files))
			}
		})
	}
}

func TestWhatACardSays(t *testing.T) {
	t.Parallel()
	desk := newDesk(t, withOutcomes())
	report := desk.report(models.Report{Assignee: desk.dana.Ref(), Status: models.StatusClosed, ReporterAnswer: new(models.AnswerFixed)})
	for _, comment := range []models.Comment{{}, {}, {IsInternal: true}} {
		comment.ReportID = report.ID
		desk.comment(desk.dana, comment)
	}
	gone := desk.report(models.Report{Assignee: models.UserRef{Type: "user", ID: "0"}})

	if got := desk.card(desk.omar, report); got.Replies != 2 || got.Internal != 1 || textOf(got.Assignee) != "Dana" || got.Answer == nil || *got.Answer != models.AnswerFixed {
		t.Errorf("the card is %+v, want two replies and a note, of Dana, confirmed", got)
	}
	if got := desk.card(desk.omar, gone); textOf(got.Assignee) != "#0" || got.Answer != nil {
		t.Errorf("the card is %+v, want the number of an account that is gone", got)
	}
}

func TestACardShowsAReplyThatWaits(t *testing.T) {
	t.Parallel()
	desk := newDesk(t, withOutcomes())
	for _, test := range []struct {
		status models.Status
		state  models.ReplyState
		want   bool
	}{
		{models.StatusNew, models.ReplyDraft, true},
		{models.StatusInProgress, models.ReplyApproved, true},
		{models.StatusInReview, models.ReplySent, false},
		{models.StatusInReview, models.ReplyDiscarded, false},
		{models.StatusClosed, models.ReplyDraft, false},
	} {
		report := desk.report(models.Report{Status: test.status})
		desk.prepared(models.PreparedReply{ReportID: report.ID, State: test.state})
		if got := desk.card(desk.omar, report).Prepared; got != test.want {
			t.Errorf("a reply that is %s, on a report that is %s: the card says %t, want %t", test.state, test.status, got, test.want)
		}
		if got := desk.open(desk.omar, report).Prepared != nil; got != test.want {
			t.Errorf("a reply that is %s, on a report that is %s: the report has one: %t, want %t", test.state, test.status, got, test.want)
		}
	}
}

func TestNewsStartsWithTheFirstVisit(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	desk.TravelTo(noon)
	old := desk.report(models.Report{})
	desk.comment(desk.lena, models.Comment{ReportID: old.ID})

	// What came in the moment of the visit is no news either.
	if got := desk.card(desk.omar, old).News; got != (news{}) {
		t.Errorf("an old report has the news %+v on the first visit, want none", got)
	}
	desk.Travel(time.Second)
	report := desk.report(models.Report{})
	desk.comment(desk.lena, models.Comment{ReportID: report.ID})
	desk.comment(desk.lena, models.Comment{ReportID: old.ID})

	// To look at the board reads nothing.
	for range 2 {
		if got := desk.card(desk.omar, report).News; got != (news{New: true, Unread: 1}) {
			t.Errorf("a new report has the news %+v", got)
		}
		if got := desk.card(desk.omar, old).News; got != (news{Unread: 1}) {
			t.Errorf("an old report has the news %+v, want its comment", got)
		}
	}
	if got := desk.card(desk.dana, report).News; got != (news{}) {
		t.Errorf("Dana has the news %+v on her first visit, want none", got)
	}
}

func TestOpeningAReportEndsItsNews(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	desk.TravelTo(noon)
	desk.board(desk.omar)
	desk.board(desk.dana)
	desk.Travel(time.Minute)
	report, other := desk.report(models.Report{}), desk.report(models.Report{})
	desk.comment(desk.lena, models.Comment{ReportID: report.ID})

	desk.open(desk.omar, report)

	desk.comment(desk.lena, models.Comment{ReportID: report.ID}) // in the same moment
	if got := desk.card(desk.omar, report).News; got != (news{}) {
		t.Errorf("Omar has the news %+v, want none", got)
	}
	if got := desk.card(desk.omar, other).News; got != (news{New: true}) {
		t.Errorf("Omar has the news %+v of the report beside it", got)
	}
	if got := desk.card(desk.dana, report).News; got != (news{New: true, Unread: 2}) {
		t.Errorf("Dana has the news %+v, want all of it", got)
	}
	desk.Travel(time.Second)
	desk.comment(desk.lena, models.Comment{ReportID: report.ID})
	if got := desk.card(desk.omar, report).News; got != (news{Unread: 1}) {
		t.Errorf("Omar has the news %+v, want the last comment", got)
	}
}

func TestWhichCommentsAreNews(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	desk.board(desk.omar)
	desk.Travel(time.Minute)
	namesake := models.UserRef{Type: "admin", ID: desk.omar.Ref().ID}

	for name, test := range map[string]struct {
		author  *testapp.User
		comment models.Comment
		unread  int
	}{
		"a reply of the reporter":            {desk.lena, models.Comment{}, 1},
		"a reply of another developer":       {desk.dana, models.Comment{}, 1},
		"a note of another developer":        {desk.dana, models.Comment{IsInternal: true}, 1},
		"a note of nobody":                   {nil, models.Comment{AuthorRole: models.RoleAI, IsInternal: true}, 1},
		"a user of another table, their key": {nil, models.Comment{Author: namesake}, 1},
		"their own reply":                    {desk.omar, models.Comment{}, 0},
		"their own note":                     {desk.omar, models.Comment{IsInternal: true}, 0},
	} {
		for _, status := range []models.Status{models.StatusNew, models.StatusClosed} {
			report := desk.report(models.Report{Status: status, CreatedAt: noon.AddDate(-1, 0, 0)})
			test.comment.ReportID = report.ID
			desk.comment(test.author, test.comment)
			if got := desk.card(desk.omar, report).News; got != (news{Unread: test.unread}) {
				t.Errorf("%s, on a report that is %s: the news is %+v, want %d unread", name, status, got, test.unread)
			}
		}
	}
}

func TestWhichReportsAreNew(t *testing.T) {
	t.Parallel()
	desk := newDesk(t)
	desk.board(desk.omar)
	desk.board(desk.dana)
	desk.Travel(time.Minute)
	open, own := desk.report(models.Report{}), testapp.CreateReport(t, desk.Client, desk.omar, models.Report{})

	if !desk.card(desk.omar, open).News.New || desk.card(desk.omar, own).News.New {
		t.Error("want the report of somebody else to be new, and their own not")
	}
	if !desk.card(desk.dana, own).News.New {
		t.Error("want the report of one developer to be new for the other")
	}
	// A change is no news, and an ended report has nothing to begin with.
	desk.ActingAs(desk.dana).PostJSON(developerPath(open)+"/priority", map[string]any{"priority": "high"}).AssertOK()
	desk.ActingAs(desk.dana).PostJSON(developerPath(open)+"/status", map[string]any{"status": "closed", "shown": "new"}).AssertOK()
	if got := desk.card(desk.omar, open).News; got != (news{}) {
		t.Errorf("a closed report has the news %+v, want none", got)
	}
	desk.ActingAs(desk.dana).PostJSON(developerPath(open)+"/status", map[string]any{"status": "in_review", "shown": "closed"}).AssertOK()
	if got := desk.card(desk.omar, open).News; got != (news{New: true}) {
		t.Errorf("a report that Omar has never opened has the news %+v, want it new again", got)
	}
}

func TestTheBoardTakesTheSameQueriesForEveryLength(t *testing.T) {
	t.Parallel()
	var queries atomic.Int64
	desk := newDesk(t, withOutcomes(), counting(&queries))
	desk.TravelTo(noon)
	add := func(reports int) {
		for i := range reports {
			assignee := testapp.CreateUser(t, desk.Client, testapp.User{Email: fmt.Sprintf("%d@example.test", i), IsDeveloper: true})
			open := desk.report(models.Report{Assignee: assignee.Ref(), Priority: new(models.PriorityLow)})
			desk.comment(desk.lena, models.Comment{ReportID: open.ID})
			desk.prepared(models.PreparedReply{ReportID: open.ID})
			createFile(t, desk.Client, models.Attachment{ReportID: open.ID, OriginalName: "a.png", MIME: new("image/png")})
			ended := desk.report(models.Report{Status: models.StatusResolved, ResolvedAt: new(noon), ReporterAnswer: new(models.AnswerFixed)})
			desk.prepared(models.PreparedReply{ReportID: ended.ID, State: models.ReplySent, SentAt: new(noon)})
			desk.plan(open, assignee)
		}
	}
	shown := func(reports int) int64 {
		before := queries.Load()
		if got := desk.board(desk.omar); len(got.Reports) != reports || got.Numbers.Resolved != reports/2 || *got.Numbers.ByAgent != reports/2 {
			t.Errorf("the board has %d reports and the numbers %+v, want %d reports", len(got.Reports), got.Numbers, reports)
		}

		return queries.Load() - before
	}

	add(3)
	shown(6) // the first visit stores that it was one
	three := shown(6)
	add(9)
	if twelve := shown(24); twelve != three {
		t.Errorf("24 reports took %d queries, and six took %d", twelve, three)
	}
}
