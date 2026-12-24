package reports_test

import (
	"testing"

	"go.laravel.com/eventtest"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/events"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// desk is an app with a reporter, two developers and the replies that agents prepared.
type desk struct {
	*laraveltest.Client
	t                testing.TB
	lena, omar, dana *testapp.User
	replies          reports.PreparedReplies
}

func newDesk(t testing.TB, client *laraveltest.Client) desk {
	t.Helper()
	users, err := people.NewUsers("user", func(user testapp.User) people.Person {
		return people.Person{Name: user.Name, Email: user.Email, Developer: user.IsDeveloper}
	})
	if err != nil {
		t.Fatal(err)
	}

	return desk{
		Client:  client,
		t:       t,
		lena:    testapp.CreateUser(t, client, testapp.User{Name: "Lena"}),
		omar:    testapp.CreateUser(t, client, testapp.User{Name: "Omar", Email: "omar@example.test", IsDeveloper: true}),
		dana:    testapp.CreateUser(t, client, testapp.User{Name: "Dana", Email: "dana@example.test", IsDeveloper: true}),
		replies: reports.PreparedReplies{Enabled: true, People: users},
	}
}

func (d desk) report(report models.Report) models.Report {
	d.t.Helper()

	return testapp.CreateReport(d.t, d.Client, d.lena, report)
}

// prepared adds a reply that an agent of Omar wrote.
func (d desk) prepared(reply models.PreparedReply) models.PreparedReply {
	d.t.Helper()

	return testapp.CreatePreparedReply(d.t, d.Client, d.omar, reply)
}

// events records what happens from now on.
func (d desk) events() *eventtest.Fake {
	d.t.Helper()

	return eventtest.New(d.Client, eventtest.Only(events.StatusChanged{}, events.Replied{}))
}

func (d desk) move(report models.Report, to models.Status, actor *testapp.User) {
	d.t.Helper()
	d.must(reports.ChangeStatus(d.Context(), report.ID, reports.Move{To: to}, actor.Ref()))
}

func (d desk) must(err error) {
	d.t.Helper()
	if err != nil {
		d.t.Fatal(err)
	}
}

func (d desk) stored(report models.Report) models.Report {
	d.t.Helper()

	return d.Find[models.Report](report.ID)
}

// history has the oldest first.
func (d desk) history(report models.Report) []models.Activity {
	d.t.Helper()
	history, err := model.Query[models.Activity]().WhereEq("feedback_item_id", report.ID).OrderBy("id").Get(d.Context())
	d.must(err)

	return history
}
