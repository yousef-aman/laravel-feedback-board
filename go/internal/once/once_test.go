package once_test

import (
	"context"
	"errors"
	"net/http/httptest"
	"os"
	"strings"
	"sync"
	"testing"
	"testing/synctest"
	"time"

	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/once"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

type creating func(ctx context.Context, remember once.Remember) (*models.Report, error)

// sender sends requests that create a report.
type sender struct {
	t      *testing.T
	client *laraveltest.Client
	guard  once.Guard
	person people.Person
}

func newSender(t *testing.T) sender {
	t.Helper()
	catalog, err := texts.NewCatalog(os.DirFS("../../lang"), nil, "en")
	if err != nil {
		t.Fatal(err)
	}

	return sender{
		t:      t,
		client: testapp.New(t),
		guard:  once.Guard{Texts: catalog},
		person: people.Person{Ref: models.UserRef{Type: "user", ID: "7"}},
	}
}

func (s sender) try(key, purpose string, create creating) (*models.Report, error) {
	request := httptest.NewRequest("POST", "/", nil)
	request.Header.Set("Idempotency-Key", key)
	ctx, cancel := context.WithTimeout(people.With(s.client.Context(), s.person), 5*time.Minute)
	defer cancel()

	return s.guard.Create(web.NewRequest(request).WithContext(ctx), purpose, create)
}

// send gives the id of the report that came back.
func (s sender) send(key string) int64 {
	s.t.Helper()

	return s.sendFor("report", key)
}

func (s sender) sendFor(purpose, key string) int64 {
	s.t.Helper()
	report, err := s.try(key, purpose, s.create)
	if err != nil {
		s.t.Fatal(err)
	}

	return report.ID
}

func (s sender) create(ctx context.Context, remember once.Remember) (*models.Report, error) {
	report := &models.Report{Project: "default", Title: "Save fails", Type: models.TypeBug, Status: models.StatusNew}
	err := db.Transaction(ctx, func(ctx context.Context) error {
		if err := model.Create(ctx, report); err != nil {
			return err
		}

		return remember(ctx, report.ID)
	})

	return report, err
}

func TestARepeatGetsWhatTheFirstRequestMade(t *testing.T) {
	t.Parallel()
	s := newSender(t)

	first := s.send("a1")

	if again := s.send("a1"); again != first {
		t.Errorf("the repeat got report %d, want %d", again, first)
	}
	if other := s.send("b2"); other == first {
		t.Error("another key got the same report")
	}
	s.client.AssertDatabaseCount("feedback_items", 2)
}

func TestAnUnusableKeyIsIgnored(t *testing.T) {
	t.Parallel()
	for name, key := range map[string]string{
		"none":                   "",
		"too long":               strings.Repeat("a", 201),
		"a space":                "a b",
		"a letter outside ASCII": "مفتاح",
		"a line break":           "a\n",
	} {
		t.Run(name, func(t *testing.T) {
			s := newSender(t)
			if s.send(key) == s.send(key) {
				t.Error("the second request got the first report")
			}
		})
	}
}

func TestTheLongestKey(t *testing.T) {
	t.Parallel()
	s := newSender(t)
	key := strings.Repeat("~", 200)

	if s.send(key) != s.send(key) {
		t.Error("the repeat made another report")
	}
}

func TestAKeyBelongsToOnePurposeOfOnePerson(t *testing.T) {
	t.Parallel()
	s := newSender(t)
	made := map[int64]bool{}

	for _, purpose := range []string{"report", "reply:7", "reply:8", "comment:7"} {
		made[s.sendFor(purpose, "a1")] = true
	}
	for _, ref := range []models.UserRef{{Type: "user", ID: "8"}, {Type: "admin", ID: "7"}} {
		s.person.Ref = ref
		made[s.send("a1")] = true
	}

	if len(made) != 6 {
		t.Errorf("6 requests made %d reports", len(made))
	}
}

func TestAKeyIsForgottenAfterAnHour(t *testing.T) {
	t.Parallel()
	s := newSender(t)
	first := s.send("a1")

	s.client.Travel(59 * time.Minute)
	if again := s.send("a1"); again != first {
		t.Errorf("the repeat got report %d, want %d", again, first)
	}
	s.client.Travel(2 * time.Minute)
	if s.send("a1") == first {
		t.Error("the key still gives the first report")
	}
}

var errBoom = errors.New("boom")

func TestARequestThatMadeNothingIsNotRemembered(t *testing.T) {
	t.Parallel()
	s := newSender(t)

	_, err := s.try("a1", "report", func(context.Context, once.Remember) (*models.Report, error) { return nil, errBoom })
	if !errors.Is(err, errBoom) {
		t.Fatalf("got the error %v, want %v", err, errBoom)
	}

	s.send("a1")
	s.client.AssertDatabaseCount("feedback_items", 1)
}

func TestWhatWasSavedIsRememberedAlthoughTheRequestFailed(t *testing.T) {
	t.Parallel()
	s := newSender(t)
	var saved int64

	_, err := s.try("a1", "report", func(ctx context.Context, remember once.Remember) (*models.Report, error) {
		report, err := s.create(ctx, remember)
		if err != nil {
			return nil, err
		}
		saved = report.ID

		return nil, errBoom
	})
	if !errors.Is(err, errBoom) {
		t.Fatalf("got the error %v, want %v", err, errBoom)
	}

	if again := s.send("a1"); again != saved {
		t.Errorf("the repeat got report %d, want %d", again, saved)
	}
	s.client.AssertDatabaseCount("feedback_items", 1)
}

func TestWhatWasRolledBackIsForgotten(t *testing.T) {
	t.Parallel()
	s := newSender(t)

	_, err := s.try("a1", "report", func(ctx context.Context, remember once.Remember) (*models.Report, error) {
		return nil, db.Transaction(ctx, func(ctx context.Context) error {
			if _, err := s.create(ctx, remember); err != nil {
				return err
			}

			return errBoom
		})
	})
	if !errors.Is(err, errBoom) {
		t.Fatalf("got the error %v, want %v", err, errBoom)
	}

	// SQLite gives it the number of the report that was rolled back.
	other := s.send("b2")
	if s.send("a1") == other {
		t.Error("the repeat got the report of another request")
	}
	s.client.AssertDatabaseCount("feedback_items", 2)
}

func TestWhatIsGoneIsMadeAgain(t *testing.T) {
	t.Parallel()
	s := newSender(t)
	first := s.send("a1")
	s.send("b2")
	if _, err := model.Destroy[models.Report](s.client.Context(), first); err != nil {
		t.Fatal(err)
	}

	if s.send("a1") == first {
		t.Error("the repeat got a report that is gone")
	}
	s.client.AssertDatabaseCount("feedback_items", 2)
}

func TestRequestsAtTheSameTimeMakeOneReport(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		s := newSender(t)
		made := make([]int64, 3)
		var group sync.WaitGroup
		for i := range made {
			group.Go(func() {
				report, err := s.try("a1", "report", func(ctx context.Context, remember once.Remember) (*models.Report, error) {
					time.Sleep(3 * time.Second)

					return s.create(ctx, remember)
				})
				if err != nil {
					t.Error(err)

					return
				}
				made[i] = report.ID
			})
		}
		group.Wait()

		if made[0] != made[1] || made[1] != made[2] {
			t.Errorf("the requests got the reports %v, want the same one", made)
		}
		s.client.AssertDatabaseCount("feedback_items", 1)
	})
}

func TestARepeatOfASlowUploadStillWaits(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		s := newSender(t)
		var group sync.WaitGroup
		group.Go(func() {
			time.Sleep(4*time.Minute - 5*time.Second)
			s.send("a1")
		})

		_, err := s.try("a1", "report", func(ctx context.Context, remember once.Remember) (*models.Report, error) {
			time.Sleep(4 * time.Minute)

			return s.create(ctx, remember)
		})
		if err != nil {
			t.Error(err)
		}
		group.Wait()

		s.client.AssertDatabaseCount("feedback_items", 1)
	})
}

func TestARepeatThatWaitsTooLongIsRefused(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		s := newSender(t)
		var waited time.Duration
		var refused error

		first, err := s.try("a1", "report", func(ctx context.Context, remember once.Remember) (*models.Report, error) {
			start := time.Now()
			_, refused = s.try("a1", "report", s.create)
			waited = time.Since(start)

			return s.create(ctx, remember)
		})
		if err != nil {
			t.Fatal(err)
		}

		if refusal, ok := errors.AsType[*api.Refusal](refused); !ok || refusal.Code != "busy" || refusal.Message != "Try again in a moment." || refusal.Data != nil {
			t.Errorf("the repeat got the error %#v, want the refusal busy", refused)
		}
		if waited != 10*time.Second {
			t.Errorf("the repeat waited %s, want 10s", waited)
		}
		if again := s.send("a1"); again != first.ID {
			t.Errorf("the next repeat got report %d, want %d", again, first.ID)
		}
		s.client.AssertDatabaseCount("feedback_items", 1)
	})
}

func TestARepeatIsAnsweredWhileTheFirstRequestTellsOthers(t *testing.T) {
	t.Parallel()
	s := newSender(t)
	var repeated *models.Report

	first, err := s.try("a1", "report", func(ctx context.Context, remember once.Remember) (*models.Report, error) {
		report, err := s.create(ctx, remember)
		if err != nil {
			return nil, err
		}
		start := time.Now()
		repeated, err = s.try("a1", "report", s.create)
		if waited := time.Since(start); waited > 5*time.Second {
			t.Errorf("the repeat waited %s", waited)
		}

		return report, err
	})

	if err != nil || repeated.ID != first.ID {
		t.Errorf("the repeat got %+v and the error %v, want report %d", repeated, err, first.ID)
	}
	s.client.AssertDatabaseCount("feedback_items", 1)
}
