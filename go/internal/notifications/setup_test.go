package notifications_test

import (
	"context"
	"fmt"
	"net/url"
	"testing"

	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/mail"
	"go.laravel.com/mailtest"
	"go.laravel.com/webtest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

const apiPath = "/feedback-board/api/v1"

// office is an app whose developer Omar gets mail about reports.
type office struct {
	*laraveltest.Client
	t          testing.TB
	locale     string
	lena, omar *testapp.User
	sent       *mailtest.Fake
}

func newOffice(t testing.TB, locale string, with ...laraveltest.Option) office {
	t.Helper()
	client := testapp.New(t, append([]laraveltest.Option{testapp.Configure(withAgents)}, with...)...)

	return office{
		Client: client,
		t:      t,
		locale: locale,
		lena:   testapp.CreateUser(t, client, testapp.User{Locale: locale}),
		omar:   testapp.CreateUser(t, client, testapp.User{Name: "Omar", Email: "omar@example.test", IsDeveloper: true, Locale: locale}),
		sent:   mailtest.New(client),
	}
}

func toOmar(cfg *feedbackboard.Config) {
	cfg.DeveloperEmails = []string{"omar@example.test"}
}

func withAgents(cfg *feedbackboard.Config) {
	toOmar(cfg)
	cfg.MCP.Enabled, cfg.MCP.Outcomes = true, "send"
}

// speaking is a browser in the language.
func (o office) speaking(locale string, user *testapp.User) *laraveltest.Client {
	return o.ActingAs(user).WithHeader("Accept", "application/json").
		WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, locale) })
}

func (o office) report(report models.Report) models.Report {
	o.t.Helper()

	return testapp.CreateReport(o.t, o.Client, o.lena, report)
}

// one gives the only mail that act sent.
func (o office) one(act func()) *mail.Email {
	o.t.Helper()
	before := len(o.sent.Emails())
	act()
	emails := o.sent.Emails()[before:]
	if len(emails) != 1 {
		o.t.Fatalf("%d mails were sent, want one: %v", len(emails), subjects(emails))
	}

	return emails[0]
}

func (o office) none(what string, act func()) {
	o.t.Helper()
	before := len(o.sent.Emails())
	act()
	if emails := o.sent.Emails()[before:]; len(emails) != 0 {
		o.t.Errorf("%s sent %v, want no mail", what, subjects(emails))
	}
}

func subjects(emails []*mail.Email) []string {
	var subjects []string
	for _, email := range emails {
		subjects = append(subjects, fmt.Sprintf("%q to %v", email.Subject, email.To))
	}

	return subjects
}

func (o office) send(browser *laraveltest.Client, path string, body map[string]any) *webtest.Response {
	return browser.PostJSON(apiPath+path, body)
}

// upload sends the fields with an image.
func (o office) upload(browser *laraveltest.Client, path string, fields url.Values) *webtest.Response {
	return browser.Upload(apiPath+path, fields, webtest.FakeImage("file", "a.png", 1, 1))
}

func move(report models.Report, to models.Status) (path string, body map[string]any) {
	return fmt.Sprintf("/board/reports/%d/status", report.ID), map[string]any{"status": to, "shown": report.Status}
}
