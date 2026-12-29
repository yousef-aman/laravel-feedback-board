package notifications_test

import (
	"context"
	"errors"
	"fmt"
	"slices"
	"strings"
	"sync"
	"testing"
	"testing/fstest"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/mail"
	"go.laravel.com/model"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func TestActsWithoutAMail(t *testing.T) {
	t.Parallel()
	o := newOffice(t, "")
	report := o.report(models.Report{})
	finished := o.report(models.Report{Status: models.StatusDeclined})
	asking := o.report(models.Report{Status: models.StatusResolved, ResolvedAt: new(time.Now().Add(-time.Hour))})
	omar, lena := o.ActingAs(o.omar), o.ActingAs(o.lena)
	board := func(report models.Report, act string) string {
		return fmt.Sprintf("/board/reports/%d/%s", report.ID, act)
	}

	o.none("an internal note", func() {
		o.send(omar, board(report, "comments"), map[string]any{"body": "Only between us", "internal": true}).AssertCreated()
	})
	o.none("a priority", func() { o.send(omar, board(report, "priority"), map[string]any{"priority": "high"}).AssertOK() })
	o.none("the start of the work", func() {
		path, body := move(report, models.StatusInProgress)
		o.send(omar, path, body).AssertOK()
	})
	o.none("filing a finished report away", func() {
		path, body := move(finished, models.StatusClosed)
		o.send(omar, path, body).AssertOK()
	})
	o.none("opening a finished report", func() {
		finished.Status = models.StatusClosed
		path, body := move(finished, models.StatusInReview)
		o.send(omar, path, body).AssertOK()
	})
	o.none("a confirmed fix", func() {
		o.send(lena, fmt.Sprintf("/reports/%d/answer", asking.ID), map[string]any{"fixed": true, "asked_at": asking.ResolvedAt}).AssertOK()
	})
	o.AssertNothingReported()
}

func TestAMailHasTheWordsOfAFormattedText(t *testing.T) {
	t.Parallel()
	o := newOffice(t, "")
	report := o.report(models.Report{})

	for name, act := range map[string]func(){
		"a reply of the developer": func() {
			o.send(o.ActingAs(o.omar), fmt.Sprintf("/board/reports/%d/comments", report.ID), map[string]any{
				"body": "It is **fixed**.", "format": "markdown", "internal": false,
			}).AssertCreated()
		},
		"a reply of the reporter": func() {
			o.send(o.ActingAs(o.lena), fmt.Sprintf("/reports/%d/replies", report.ID), map[string]any{
				"body": "It is **fixed**.", "format": "markdown",
			}).AssertCreated()
		},
	} {
		sent := o.one(act)
		for _, text := range []string{sent.HTML, sent.Text} {
			if !strings.Contains(text, "It is fixed.") {
				t.Errorf("the mail about %s says\n%s", name, text)
			}
		}
	}
}

func TestNobodyGetsMailAboutTheirOwnAct(t *testing.T) {
	t.Parallel()
	o := newOffice(t, "", testapp.Configure(func(cfg *feedbackboard.Config) {
		toOmar(cfg)
		cfg.DeveloperEmails = []string{"OMAR@example.test", "dana@example.test", "Dana@example.test"}
	}))
	omar := o.ActingAs(o.omar)

	sent := o.one(func() {
		o.send(omar, "/reports", map[string]any{"type": "bug", "title": "Save fails"}).AssertCreated()
	})
	if !sent.HasTo("dana@example.test") {
		t.Errorf("the mail went to %v, want Dana alone", sent.To)
	}
	own, err := model.Query[models.Report]().First(o.Context())
	if err != nil {
		t.Fatal(err)
	}
	o.none("a developer's answer to themselves", func() {
		o.send(omar, fmt.Sprintf("/board/reports/%d/comments", own.ID), map[string]any{"body": "Done", "internal": false}).AssertCreated()
	})
	o.none("a developer who closes their own report", func() {
		path, body := move(own, models.StatusClosed)
		o.send(omar, path, body).AssertOK()
	})
}

func TestReportersWithoutAnAddress(t *testing.T) {
	t.Parallel()
	o := newOffice(t, "")
	gone := testapp.CreateUser(t, o.Client, testapp.User{Name: "Yara", Email: "yara@example.test"})
	silent := testapp.CreateUser(t, o.Client, testapp.User{Name: "Sami"})
	if err := model.Update(o.Context(), silent, db.Values{"email": ""}); err != nil {
		t.Fatal(err)
	}
	ofGone, ofSilent := testapp.CreateReport(t, o.Client, gone, models.Report{}), testapp.CreateReport(t, o.Client, silent, models.Report{})
	if err := model.Delete(o.Context(), gone); err != nil {
		t.Fatal(err)
	}
	ofNobody := o.report(models.Report{})
	if err := model.Update(o.Context(), &ofNobody, db.Values{"reporter": models.UserRef{}}); err != nil {
		t.Fatal(err)
	}

	for who, report := range map[string]models.Report{"a deleted reporter": ofGone, "a reporter without an address": ofSilent, "nobody": ofNobody} {
		o.none(who, func() {
			path, body := move(report, models.StatusResolved)
			o.send(o.ActingAs(o.omar), path, body).AssertOK()
		})
	}
	o.AssertNothingReported()
}

// notify is an app that finds its developers itself.
func notify(find func(ctx context.Context) ([]testapp.User, error)) laraveltest.Option {
	return laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Packages = []laravel.Package{feedbackboard.New[testapp.User](toOmar).NotifyDevelopers(find)}
	})
}

func TestTheAppChoosesTheDevelopers(t *testing.T) {
	t.Parallel()
	o := newOffice(t, "", notify(func(ctx context.Context) ([]testapp.User, error) {
		return model.Query[testapp.User]().WhereEq("is_developer", true).OrderBy("name").Get(ctx)
	}))
	testapp.CreateUser(t, o.Client, testapp.User{Name: "Dana", Email: "dana@example.test", IsDeveloper: true, Locale: "ar"})
	testapp.CreateUser(t, o.Client, testapp.User{Name: "Zoe", Email: "zoe@example.test", IsDeveloper: true, Locale: "fr"})

	o.send(o.speaking("fr", o.omar), "/reports", map[string]any{"type": "bug", "title": "Save fails"}).AssertCreated()
	o.send(o.speaking("fr", o.lena), "/reports", map[string]any{"type": "bug", "title": "Load fails"}).AssertCreated()

	got := subjects(o.sent.Emails())
	want := []string{
		`"ملاحظة جديدة: Save fails" to [dana@example.test]`,
		`"Nouveau signalement\u00a0: Save fails" to [zoe@example.test]`,
		`"ملاحظة جديدة: Load fails" to [dana@example.test]`,
		`"Nouveau signalement\u00a0: Load fails" to [omar@example.test]`,
		`"Nouveau signalement\u00a0: Load fails" to [zoe@example.test]`,
	}
	if !slices.Equal(got, want) {
		t.Errorf("the mails are\n%s\nwant\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"))
	}
}

func TestAFailedSearchForTheDevelopersIsOnlyReported(t *testing.T) {
	t.Parallel()
	errDown := errors.New("the users are away")
	o := newOffice(t, "", notify(func(context.Context) ([]testapp.User, error) { return nil, errDown }))

	o.none("a report", func() {
		o.send(o.ActingAs(o.lena), "/reports", map[string]any{"type": "bug", "title": "Save fails"}).AssertCreated()
	})
	o.AssertReported(errDown)
}

// refusing is a mail server that takes no mail for one address.
type refusing struct {
	address string
	mutex   *sync.Mutex
	sent    *[]string
}

var errRefused = errors.New("mailbox unavailable")

func (r refusing) Send(_ context.Context, email *mail.Email) error {
	if email.HasTo(r.address) {
		return errRefused
	}
	r.mutex.Lock()
	defer r.mutex.Unlock()
	*r.sent = append(*r.sent, email.To[0].Email)

	return nil
}

func TestAFailedMailIsOnlyReported(t *testing.T) {
	t.Parallel()
	var sent []string
	server := refusing{address: "omar@example.test", mutex: new(sync.Mutex), sent: &sent}
	client := testapp.New(t,
		testapp.Configure(func(cfg *feedbackboard.Config) {
			cfg.DeveloperEmails = []string{"omar@example.test", "dana@example.test"}
		}),
		laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
			options.Configure = func(cfg *config.Config, _ *config.Env) { cfg.Mail.Mailer = "refusing" }
			options.Register = func(app *laravel.Registrar) error {
				app.Mailer("refusing", server)

				return nil
			}
		}),
	)
	lena := testapp.CreateUser(t, client, testapp.User{})

	client.ActingAs(lena).PostJSON(apiPath+"/reports", map[string]any{"type": "bug", "title": "Save fails"}).AssertCreated()

	client.AssertDatabaseCount("feedback_items", 1)
	client.AssertReported(errRefused)
	if !slices.Equal(sent, []string{"dana@example.test"}) {
		t.Errorf("the mail went to %v, want Dana, too", sent)
	}
}

func TestATitleThatNoSubjectMayHave(t *testing.T) {
	t.Parallel()
	o := newOffice(t, "")
	report := o.report(models.Report{Title: "Save\r\nBcc: all@example.test\tfails\x1b"})

	sent := o.one(func() {
		path, body := move(report, models.StatusResolved)
		o.send(o.ActingAs(o.omar), path, body).AssertOK()
	})
	if sent.Subject != "Resolved: Save Bcc: all@example.test fails" {
		t.Errorf("the subject is %q", sent.Subject)
	}
}

func TestAnyTextCanNameTheReportAndTheReader(t *testing.T) {
	t.Parallel()
	o := newOffice(t, "", laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Packages = []laravel.Package{feedbackboard.New[testapp.User](toOmar, func(cfg *feedbackboard.Config) {
			cfg.Texts = fstest.MapFS{"en.json": {Data: []byte(`{"mail": {
				"greeting": "Hello :name",
				"declined_subject": "[:app #:id] :title",
				"declined_line": ":type by :reporter is now :status",
				"view_report": "Open #:id"
			}}`)}}
		})}
	}))
	report := o.report(models.Report{Title: "Save fails", ReporterName: new("Lena\tHart")})

	sent := o.one(func() {
		path, body := move(report, models.StatusDeclined)
		o.send(o.ActingAs(o.omar), path, body).AssertOK()
	})
	if want := fmt.Sprintf("[Acme #%d] Save fails", report.ID); sent.Subject != want {
		t.Errorf("the subject is %q, want %q", sent.Subject, want)
	}
	for _, want := range []string{
		"Hello Lena\n",
		"Bug by Lena Hart is now Declined",
		fmt.Sprintf("Open #%d: https://app.test/", report.ID),
		fmt.Sprintf("If the “Open #%d” button does not work", report.ID),
	} {
		if !strings.Contains(sent.Text, want) {
			t.Errorf("the mail has no %q:\n%s", want, sent.Text)
		}
	}
}

func TestThePlainTextOfAMail(t *testing.T) {
	t.Parallel()
	o := newOffice(t, "")
	report := o.report(models.Report{Title: "Save fails", ReporterName: new("Lena")})

	sent := o.one(func() {
		o.send(o.ActingAs(o.lena), fmt.Sprintf("/reports/%d/replies", report.ID), map[string]any{"body": "One\n\n<b>Two</b>"}).AssertCreated()
	})
	want := fmt.Sprintf("#%d · Bug · \u2068Lena\u2069 · New\n\u2068Save fails\u2069\n\n    \u2068One\u2069\n\n    \u2068<b>Two</b>\u2069\n", report.ID)
	if !strings.Contains(sent.Text, want) {
		t.Errorf("the text is\n%s\nwant in it\n%s", sent.Text, want)
	}
}

func TestMailCanBeTurnedOff(t *testing.T) {
	t.Parallel()
	o := newOffice(t, "", testapp.Configure(func(cfg *feedbackboard.Config) {
		toOmar(cfg)
		cfg.Mail = false
	}))
	o.none("an app without mail", func() {
		o.send(o.ActingAs(o.lena), "/reports", map[string]any{"type": "bug", "title": "Save fails"}).AssertCreated()
	})
}

func TestTheAppReplacesTheView(t *testing.T) {
	t.Parallel()
	o := newOffice(t, "", laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Views = fstest.MapFS{
			"home.html":                       {Data: []byte("Home")},
			"vendor/feedback-board/mail.html": {Data: []byte(`{{ .Kind }} to {{ .Name }}: {{ .Line }} {{ .Quote }} {{ .Report.Title }}, {{ .Report.Description }}, {{ .Report.Type }}, {{ .Report.Status }} {{ route .Route "report" .Report.ID }}`)},
		}
	}))
	report := o.report(models.Report{Title: "Save fails", Description: new("Since **Monday**"), DescriptionFormat: new(models.FormatMarkdown)})

	sent := o.one(func() {
		if err := reports.AddComment(o.Context(), &models.Comment{ReportID: report.ID, Author: o.omar.Ref(), AuthorRole: models.RoleDeveloper, Body: "Which <browser>?"}); err != nil {
			t.Fatal(err)
		}
		o.Get("/")
	})
	want := fmt.Sprintf("reply to Lena: There is a new reply on report #%d. [Which &lt;browser&gt;?] Save fails, Since Monday, bug, new https://app.test/feedback-board/feedback?report=%[1]d", report.ID)
	if sent.HTML != want {
		t.Errorf("the mail is\n%s\nwant\n%s", sent.HTML, want)
	}
}
