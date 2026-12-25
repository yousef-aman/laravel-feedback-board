package feedbackboard_test

import (
	"context"
	"testing"

	"go.laravel.com/webtest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

func TestARemovalIsFinishedWhenTheBrowserGoesAway(t *testing.T) {
	t.Parallel()
	client := testapp.New(t, testapp.Configure(func(cfg *feedbackboard.Config) { cfg.UserType = "member" }))
	user := testapp.CreateUser(t, client, testapp.User{})
	lena := client.ActingAs(user)
	gone, leave := context.WithCancel(client.Context())
	leave()
	send := func() models.Report {
		res := lena.PostJSON("/feedback-board/api/v1/reports", map[string]any{"type": "bug", "title": "Save fails"}).AssertCreated()
		lena.Upload(testapp.FilesURL(res), nil, webtest.FakeImage("file", "shot.png", 2, 2)).AssertCreated()

		return first[models.Report](t, client)
	}

	report := send()
	for _, want := range []int{1, 0} {
		if count, err := feedbackboard.ForgetReporter(gone, user.AuthIdentifier()); err != nil || count != want {
			t.Errorf("%d reports were changed, want %d: %v", count, want, err)
		}
	}
	if stored := testapp.StoredFiles(t, client); len(stored) != 0 {
		t.Errorf("the disk still has %v", stored)
	}

	if found, err := feedbackboard.DeleteReport(gone, report.ID); err != nil || !found {
		t.Errorf("the report was deleted: %v: %v", found, err)
	}
	report = send()
	for _, want := range []bool{true, false} {
		if found, err := feedbackboard.DeleteReport(gone, report.ID); err != nil || found != want {
			t.Errorf("the next report was deleted: %v, want %v: %v", found, want, err)
		}
	}
	client.AssertDatabaseEmpty("feedback_items")
	if stored := testapp.StoredFiles(t, client); len(stored) != 0 {
		t.Errorf("the disk still has %v", stored)
	}
}
