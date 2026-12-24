package handlers_test

import (
	"fmt"
	"net/http"
	"net/url"
	"slices"
	"strings"
	"testing"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/eventtest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/middleware"
	"go.laravel.com/model"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

const (
	boardPath    = "/feedback-board"
	reportsPath  = boardPath + "/api/v1/reports"
	commentsPath = boardPath + "/api/v1/comments"
)

// body is a report that is accepted, with the given fields changed.
func body(change map[string]any) map[string]any {
	fields := map[string]any{"type": "bug", "title": "Save fails"}
	for name, value := range change {
		fields[name] = value
	}

	return fields
}

func onlyReport(t *testing.T, client *laraveltest.Client) models.Report {
	t.Helper()
	all, err := model.Query[models.Report]().Get(client.Context())
	if err != nil || len(all) != 1 {
		t.Fatalf("found %d reports, want 1: %v", len(all), err)
	}

	return all[0]
}

func TestAReportIsStoredForWhoeverIsSignedIn(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	client.TravelTo(time.Date(2026, 5, 4, 10, 0, 0, 0, time.UTC))
	lena := testapp.CreateUser(t, client, testapp.User{Name: "Lena Hart", Email: "lena@example.test"})
	dispatched := eventtest.New(client, eventtest.Only(events.Created{}))

	res := client.ActingAs(lena).WithHeader("User-Agent", "Probe/1.0").PostJSON(reportsPath, map[string]any{
		"type": "feature", "title": " Dark mode ", "description": "Please",
		"status": "closed", "priority": "urgent", "reporter_id": 999,
	})

	report := onlyReport(t, client)
	res.AssertCreated().AssertHeader("Cache-Control", "no-store, private").AssertExactJSON(map[string]any{"data": map[string]any{
		"id":  report.ID,
		"url": fmt.Sprintf("http://example.com/feedback-board/feedback?report=%d", report.ID),
		"attachments": map[string]any{
			"url":        fmt.Sprintf("http://example.com/feedback-board/api/v1/reports/%d/attachments", report.ID),
			"max_files":  10,
			"open_until": "2026-05-04T10:30:00+00:00",
		},
	}})
	client.AssertDatabaseHas("feedback_items", map[string]any{
		"project": "default", "type": "feature", "title": "Dark mode", "description": "Please", "status": "new", "priority": nil,
		"reporter_type": "user", "reporter_id": lena.AuthIdentifier(), "reporter_name": "Lena Hart", "reporter_email": "lena@example.test",
	})
	client.AssertDatabaseHas("feedback_activities", map[string]any{
		"feedback_item_id": report.ID, "actor_type": "user", "actor_id": lena.AuthIdentifier(), "action": "created", "to_status": "new",
	})
	if meta := report.Meta.V; meta.UserAgent != "Probe/1.0" || meta.Locale != "en" || meta.Context == nil {
		t.Errorf("the report says %+v about its page", meta)
	}
	if got := dispatched.Dispatched[events.Created](); !slices.Equal(got, []events.Created{{ReportID: report.ID}}) {
		t.Errorf("the app was told %+v", got)
	}
}

func TestWhoMaySendAReport(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	former := testapp.CreateUser(t, client, testapp.User{CannotReport: true})

	// A browser that asks for a page gets JSON here too, as only scripts use the API.
	client.WithHeader("Accept", "text/html").PostJSON(reportsPath, body(nil)).
		AssertUnauthorized().AssertHeader("Content-Type", "application/json")
	client.ActingAs(former).PostJSON(reportsPath, map[string]any{}).AssertForbidden()

	client.AssertDatabaseEmpty("feedback_items")
}

func TestTheFieldsOfAReportAreChecked(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))

	for name, test := range map[string]struct {
		field string
		value any
	}{
		"no type":            {"type", nil},
		"an unknown type":    {"type", "nope"},
		"no title":           {"title", "  "},
		"a long title":       {"title", strings.Repeat("a", 256)},
		"a long description": {"description", strings.Repeat("a", 16001)},
		"a NUL character":    {"title", "a\x00b"},
	} {
		t.Run(name, func(t *testing.T) {
			lena.PostJSON(reportsPath, body(map[string]any{test.field: test.value})).AssertUnprocessable().AssertInvalid(test.field)
		})
	}

	// A form may send any bytes, which JSON can't.
	lena.Post(reportsPath, url.Values{"type": {"bug"}, "title": {"caf\xE9"}, "description": {"\xFF\xFE"}}).
		AssertUnprocessable().AssertInvalid("title", "description")
	lena.PostBody(reportsPath, "application/json", []byte("{\"type\":\"bug\",\"title\":\"caf\xE9\"}")).AssertBadRequest()
	client.AssertDatabaseEmpty("feedback_items")

	longest := strings.Repeat("😀", 16000)
	lena.PostJSON(reportsPath, body(map[string]any{"title": strings.Repeat("ش", 255), "description": longest})).AssertCreated()
	if report := onlyReport(t, client); *report.Description != longest {
		t.Errorf("the longest description was stored with %d bytes, want %d", len(*report.Description), len(longest))
	}
}

// withoutTrimming is an app that has only panels of Filament, which need the spaces that people type.
var withoutTrimming = laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
	own := options.Middleware
	options.Middleware = func(m *laravel.Middleware, cfg *config.Config) {
		own(m, cfg)
		m.Remove(middleware.TrimStrings{}, middleware.ConvertEmptyStrings{})
	}
})

func TestTheFieldsAreTrimmedInEveryApp(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, withoutTrimming)
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))

	lena.PostJSON(reportsPath, body(map[string]any{"title": " Dark mode ", "description": " "})).AssertCreated()

	client.AssertDatabaseHas("feedback_items", map[string]any{"title": "Dark mode", "description": nil})
}

func TestTheAddressOfTheReportsPage(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{})).WithHeader("Referer", "https://app.test/header")

	for name, test := range map[string]struct {
		page any
		want string
	}{
		"the page says it":     {map[string]any{"url": "https://app.test/page"}, "https://app.test/page"},
		"as long as it may be": {map[string]any{"url": strings.Repeat("é", 2048)}, strings.Repeat("é", 2048)},
		"nothing about it":     {nil, "https://app.test/header"},
		"a text for the page":  {"x", "https://app.test/header"},
		"a list for the url":   {map[string]any{"url": []string{"a"}}, "https://app.test/header"},
		"an empty url":         {map[string]any{"url": ""}, "https://app.test/header"},
		"too long":             {map[string]any{"url": strings.Repeat("a", 2049)}, "https://app.test/header"},
	} {
		t.Run(name, func(t *testing.T) {
			created := lena.PostJSON(reportsPath, body(map[string]any{"page": test.page})).AssertCreated()
			report := client.Find[models.Report](created.JSON[struct {
				Data struct {
					ID int64 `json:"id"`
				} `json:"data"`
			}]().Data.ID)
			if got := report.Meta.V.URL; got != test.want {
				t.Errorf("got %q, want %q", got, test.want)
			}
		})
	}
}

func TestBrokenBytesInAHeaderAreKeptAsText(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))

	lena.WithHeader("User-Agent", "Old\xE9Phone").WithHeader("Referer", "https://app.test/caf\xE9").
		PostJSON(reportsPath, body(nil)).AssertCreated()

	if meta := onlyReport(t, client).Meta.V; meta.UserAgent != "Old?Phone" || meta.URL != "https://app.test/caf?" {
		t.Errorf("the report says %+v about its page", meta)
	}
}

func TestALongHeaderDoesNotFillTheReport(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))

	lena.WithHeader("User-Agent", strings.Repeat("é", 6000)).WithHeader("Referer", "https://app.test/"+strings.Repeat("x", 2048)).
		PostJSON(reportsPath, body(nil)).AssertCreated()

	if meta := onlyReport(t, client).Meta.V; meta.UserAgent != strings.Repeat("é", 2048) || meta.URL != "" {
		t.Errorf("the report keeps %d bytes of the browser and the address %q", len(meta.UserAgent), meta.URL)
	}
}

func TestReportsAreLimitedPerUser(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, testapp.Configure(func(cfg *feedbackboard.Config) { cfg.ReportsPerMinute = 2 }))
	client.Freeze()
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))
	yara := client.ActingAs(testapp.CreateUser(t, client, testapp.User{Email: "yara@example.test"}))

	lena.PostJSON(reportsPath, body(nil)).AssertCreated()
	lena.PostJSON(reportsPath, body(nil)).AssertCreated()
	lena.PostJSON(reportsPath, body(nil)).AssertTooManyRequests()
	yara.PostJSON(reportsPath, body(nil)).AssertCreated()

	client.Travel(time.Minute)
	lena.PostJSON(reportsPath, body(nil)).AssertCreated()
}

func TestAReportFromAnotherSiteIsRefused(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := client.ActingAs(testapp.CreateUser(t, client, testapp.User{}))

	// The form shows "your session has ended" by this header.
	lena.WithHeader("Sec-Fetch-Site", "").PostJSON(reportsPath, body(nil)).
		AssertStatus(http.StatusForbidden).AssertHeader("X-CSRF-Error", "token-mismatch")
	lena.WithHeader("Sec-Fetch-Site", "cross-site").PostJSON(reportsPath, body(nil)).AssertForbidden()

	client.AssertDatabaseEmpty("feedback_items")
}
