package api_test

import (
	"net/http"
	"testing"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/laraveltest"
	"go.laravel.com/routing"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
)

// answering is an app with one address, which answers with res.
func answering(t *testing.T, res *web.Response) *laraveltest.Client {
	t.Helper()

	return laraveltest.New(t, laravel.Options{Routes: laravel.Routes{
		API: func(route *routing.Router, _ *config.Config) {
			route.Get("/answer", func(*web.Request) *web.Response { return res })
		},
	}}, laraveltest.Env(map[string]string{"DATABASE_URL": ""}))
}

func TestBrokenTextInARowStillGetsAnAnswer(t *testing.T) {
	client := answering(t, api.Answer(map[string]string{"title": "Caf\xe9 <b>"}))

	client.GetJSON("/api/answer").AssertOK().AssertExactJSON(map[string]any{"data": map[string]any{"title": "Caf\ufffd <b>"}})
}

func TestARefusalBringsWhatTheScreenNeeds(t *testing.T) {
	refusal := api.Refusal{Code: "settled", Message: "The report is already settled."}
	answeringTo := func(refusal api.Refusal) *laraveltest.Client { return answering(t, web.Fail(&refusal)) }

	answeringTo(refusal).GetJSON("/api/answer").AssertStatus(http.StatusConflict).
		AssertExactJSON(map[string]any{"message": "The report is already settled.", "code": "settled"})

	refusal.Data = map[string]any{"id": 7}
	answeringTo(refusal).GetJSON("/api/answer").AssertStatus(http.StatusConflict).
		AssertExactJSON(map[string]any{"message": "The report is already settled.", "code": "settled", "data": map[string]any{"id": 7}})
}

func TestTimesAreInUTC(t *testing.T) {
	at := time.Date(2026, 12, 24, 1, 30, 5, 999, time.FixedZone("Riyadh", 3*60*60))

	text, err := api.Time(at).MarshalText()
	if err != nil {
		t.Fatal(err)
	}
	if string(text) != "2026-12-23T22:30:05+00:00" {
		t.Errorf("got %s", text)
	}
}
