package notifications_test

import (
	_ "embed"
	"encoding/json/v2"
	"fmt"
	"html"
	"net/url"
	"reflect"
	"regexp"
	"strconv"
	"strings"
	"testing"
	"time"

	"go.laravel.com/mail"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// recording has the mails that every edition of the board sends, by language and by what happened.
//
//go:embed testdata/mails.json
var recording string

type letter struct {
	Subject string
	Dir     string
	Lines   []string
	URL     string
	Help    string
}

const (
	title = "زر *الحفظ* <b>(Orders)</b> رقم 15"
	words = "  1. Try [this](https://evil.test) <script>alert(1)</script>\r\n\r\n\t*جرّب* (Ctrl+F5) أولًا. "
)

func TestMailsAreTheRecordedOnes(t *testing.T) {
	t.Parallel()
	noon := time.Date(2026, 10, 31, 12, 0, 0, 0, time.UTC)

	// Each act sends its mail about the report, which it may have to prepare.
	acts := map[string]func(o office, report models.Report){
		"reporter replied": func(o office, report models.Report) {
			o.send(o.speaking(o.locale, o.lena), fmt.Sprintf("/reports/%d/replies", report.ID), map[string]any{"body": words}).AssertCreated()
		},
		"reporter sent an image": func(o office, report models.Report) {
			o.upload(o.speaking(o.locale, o.lena), fmt.Sprintf("/reports/%d/replies", report.ID), nil).AssertCreated()
		},
		"replied": func(o office, report models.Report) {
			o.send(o.ActingAs(o.omar), fmt.Sprintf("/board/reports/%d/comments", report.ID), map[string]any{"body": words, "internal": false}).AssertCreated()
		},
		"replied with an image": func(o office, report models.Report) {
			o.upload(o.ActingAs(o.omar), fmt.Sprintf("/board/reports/%d/comments", report.ID), url.Values{"internal": {"0"}}).AssertCreated()
		},
	}
	for name, note := range map[string]string{"reopened": "", "reopened with a note": words} {
		acts[name] = func(o office, report models.Report) {
			o.send(o.speaking(o.locale, o.lena), fmt.Sprintf("/reports/%d/answer", report.ID),
				map[string]any{"fixed": false, "asked_at": noon.Add(-time.Hour), "note": note}).AssertOK()
		}
	}
	for _, status := range []models.Status{models.StatusResolved, models.StatusClosed, models.StatusDeclined} {
		acts[string(status)] = func(o office, report models.Report) {
			path, body := move(report, status)
			o.send(o.ActingAs(o.omar), path, body).AssertOK()
		}
		acts[string(status)+" with a reply"] = func(o office, report models.Report) {
			reply := testapp.CreatePreparedReply(o.t, o.Client, o.omar, models.PreparedReply{ReportID: report.ID, Outcome: status, Body: words})
			o.send(o.ActingAs(o.omar), fmt.Sprintf("/board/reports/%d/prepared/send", report.ID), map[string]any{"fingerprint": reply.Fingerprint()}).AssertOK()
		}
	}

	for locale, letters := range recorded(t, 0) {
		for name := range letters {
			t.Run(locale+"/"+name, func(t *testing.T) {
				t.Parallel()
				o := newOffice(t, locale)
				o.TravelTo(noon)
				report := models.Report{Title: title}
				if strings.HasPrefix(name, "reopened") {
					report.Status, report.ResolvedAt = models.StatusResolved, new(noon.Add(-time.Hour))
				}
				var email *mail.Email
				if name == "created" {
					email = o.one(func() {
						report.ID = o.send(o.speaking(locale, o.lena), "/reports", map[string]any{"type": "bug", "title": title}).AssertCreated().
							JSON[struct {
							Data struct {
								ID int64 `json:"id"`
							} `json:"data"`
						}]().Data.ID
					})
				} else {
					act, ok := acts[name]
					if !ok {
						t.Fatalf("no act sends the mail %q", name)
					}
					report = o.report(report)
					email = o.one(func() { act(o, report) })
				}

				want := recorded(t, report.ID)[locale][name]
				to := "omar@example.test"
				if strings.Contains(want.URL, "/feedback?") {
					to = "lena@example.test"
				}
				if len(email.To) != 1 || !email.HasTo(to) {
					t.Errorf("it went to %v, want %s", email.To, to)
				}
				if got := read(t, email); !reflect.DeepEqual(got, want) {
					t.Errorf("the mail is\n%+v\nwant\n%+v", got, want)
				}
			})
		}
	}
}

func recorded(t *testing.T, reportID int64) map[string]map[string]letter {
	t.Helper()
	data := strings.ReplaceAll(recording, "{id}", strconv.FormatInt(reportID, 10))
	var letters map[string]map[string]letter
	if err := json.Unmarshal([]byte(data), &letters, json.MatchCaseInsensitiveNames(true)); err != nil {
		t.Fatal(err)
	}

	return letters
}

var (
	part  = regexp.MustCompile(`(?s)<div dir="(ltr|rtl)" style="text-align: (left|right);">(.*)</div>`)
	block = regexp.MustCompile(`(?s)<(?:h1|p|td)\b[^>]*>(.*?)</(?:h1|p|td)>`)
	link  = regexp.MustCompile(`<a href="([^"]*)" class="button`)
	tag   = regexp.MustCompile(`<[^>]*>`)
)

// read takes the words out of the HTML. What someone wrote is lost here if it is still markup.
func read(t *testing.T, email *mail.Email) letter {
	t.Helper()
	body, finePrint, _ := strings.Cut(email.HTML, `class="fine-print"`)
	content, help := part.FindStringSubmatch(body), part.FindStringSubmatch(strings.Split(finePrint, `class="footer"`)[0])
	if content == nil || help == nil || content[1] != help[1] || (content[1] == "rtl") != (content[2] == "right") {
		t.Fatalf("the mail has no direction:\n%s", email.HTML)
	}
	around := strings.Contains(email.HTML, "<style>.header, .footer { direction: rtl; text-align: right; }</style>")
	if around != (content[1] == "rtl") {
		t.Errorf("the first and the last line of a mail that is %s are right to left: %v", content[1], around)
	}
	text := func(markup string) string {
		return strings.Join(strings.Fields(html.UnescapeString(tag.ReplaceAllString(markup, " "))), " ")
	}

	got := letter{Subject: email.Subject, Dir: content[1], Help: text(help[3])}
	for _, found := range block.FindAllStringSubmatch(content[3], -1) {
		got.Lines = append(got.Lines, text(found[1]))
	}
	if found := link.FindStringSubmatch(content[3]); found != nil {
		got.URL = html.UnescapeString(found[1])
	}

	return got
}
