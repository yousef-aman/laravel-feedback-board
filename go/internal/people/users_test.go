package people_test

import (
	"context"
	"fmt"
	"strings"
	"sync/atomic"
	"testing"
	"uuid"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/webtest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

// Member is the user model of an app with UUID keys.
type Member struct {
	model.Model

	ID   uuid.UUID
	Name string
}

func (m Member) AuthIdentifier() string  { return m.ID.String() }
func (Member) AuthPassword() string      { return "" }
func (Member) AuthRememberToken() string { return "" }

func (m Member) FeedbackPerson() feedbackboard.Person {
	return feedbackboard.Person{Name: m.Name}
}

// Account is the user model of an app whose keys are texts of its own.
type Account struct {
	model.Model

	ID string
}

func (a Account) AuthIdentifier() string  { return a.ID }
func (Account) AuthPassword() string      { return "" }
func (Account) AuthRememberToken() string { return "" }

func (Account) FeedbackPerson() feedbackboard.Person { return feedbackboard.Person{Developer: true} }

var createMembersTable = db.Migration{
	Name: "2026_01_01_000000_create_members_table",
	Run: func(ctx context.Context) error {
		if err := schema.Create(ctx, "accounts", func(table *schema.Blueprint) { table.String("id").Primary() }); err != nil {
			return err
		}

		return schema.Create(ctx, "members", func(table *schema.Blueprint) {
			table.UUID("id").Primary()
			table.String("name")
		})
	},
}

// withMembers adds those tables to every app here, as the tests of a package may share a database.
var withMembers = laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
	options.Migrations = append(options.Migrations, createMembersTable)
})

func newAppOf[U feedbackboard.User](t *testing.T) *laraveltest.Client {
	t.Helper()

	return testapp.New(t, withMembers, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Packages = []laravel.Package{feedbackboard.New[U]()}
		options.Middleware = func(m *laravel.Middleware, _ *config.Config) { m.Web.Append(auth.Session[U]{}) }
	}))
}

func ref(id string) models.UserRef {
	return models.UserRef{Type: "user", ID: models.RefText(id)}
}

func find[U auth.Authenticatable](t *testing.T, client *laraveltest.Client, describe func(user U) people.Person, refs ...models.UserRef) map[models.UserRef]people.Person {
	t.Helper()
	users, err := people.NewUsers("user", describe)
	if err != nil {
		t.Fatal(err)
	}
	found, err := users.Find(client.Context(), refs)
	if err != nil {
		t.Fatal(err)
	}

	return found
}

func TestUsersWithUUIDKeys(t *testing.T) {
	t.Parallel()
	client := newAppOf[Member](t)
	lena, yara := &Member{Name: "Lena"}, &Member{Name: "Yara"}
	for _, member := range []*Member{lena, yara} {
		if err := model.Create(client.Context(), member); err != nil {
			t.Fatal(err)
		}
	}
	key := lena.ID.String()

	created := client.ActingAs(lena).
		PostJSON("/feedback-board/api/v1/reports", map[string]any{"type": "bug", "title": "Save fails"}).AssertCreated()
	client.AssertDatabaseHas("feedback_items", db.Values{"reporter_type": "user", "reporter_id": key, "reporter_name": "Lena"})

	file := webtest.FakeImage("file", "a.png", 1, 1)
	client.ActingAs(yara).Upload(testapp.FilesURL(created), nil, file).AssertForbidden()
	client.ActingAs(lena).Upload(testapp.FilesURL(created), nil, file).AssertCreated()

	found := find(t, client, func(member Member) people.Person { return people.Person{Name: member.Name} },
		ref(key), ref("6ba7b810-9dad-11d1-80b4-00c04fd430c8"), ref("not a UUID"))
	if len(found) != 1 || found[ref(key)].Name != "Lena" {
		t.Errorf("found %v, want Lena alone", found)
	}
}

func TestUsersWithTextKeys(t *testing.T) {
	t.Parallel()
	client := newAppOf[Member](t)
	if err := model.Create(client.Context(), &Account{ID: `le"na`}); err != nil {
		t.Fatal(err)
	}

	found := find(t, client, func(Account) people.Person { return people.Person{} }, ref(`le"na`), ref("yara"))
	if len(found) != 1 || found[ref(`le"na`)].Label() != `#le"na` {
		t.Errorf("found %v, want one account", found)
	}
}

func TestAKeyCanHave255Characters(t *testing.T) {
	t.Parallel()
	client := newAppOf[Account](t)
	key := strings.Repeat("k", 255)
	account := &Account{ID: key}
	if err := model.Create(client.Context(), account); err != nil {
		t.Fatal(err)
	}
	board := client.ActingAs(account)

	const api = "/feedback-board/api/v1/"
	board.PostJSON(api+"reports", map[string]any{"type": "bug", "title": "Save fails"}).AssertCreated()
	report, err := model.Query[models.Report]().WhereEq("reporter_id", key).First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	at := fmt.Sprintf("%sboard/reports/%d", api, report.ID)
	board.PostJSON(at+"/assignee", map[string]any{"assignee": "me"}).AssertOK()
	board.PostJSON(at+"/comments", map[string]any{"body": "Seen.", "internal": true}).AssertCreated()

	for table, column := range map[string]string{
		"feedback_items": "assignee_id", "feedback_comments": "author_id",
		"feedback_activities": "actor_id", "feedback_reads": "reader_id",
	} {
		client.AssertDatabaseHas(table, db.Values{column: key})
	}
}

func TestManyUsersTakeOneQuery(t *testing.T) {
	t.Parallel()
	var queries atomic.Int64
	client := testapp.New(t, withMembers, laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.QueryListener = func(_ context.Context, query db.ExecutedQuery) {
			if strings.Contains(query.SQL, "users") {
				queries.Add(1)
			}
		}
	}))
	lena := testapp.CreateUser(t, client, testapp.User{Name: "Lena"})
	omar := testapp.CreateUser(t, client, testapp.User{Name: "Omar", Email: "omar@example.test"})
	describe := func(user testapp.User) people.Person { return people.Person{Name: user.Name} }
	queries.Store(0)

	other := models.UserRef{Type: "admin", ID: models.RefText(lena.AuthIdentifier())}
	found := find(t, client, describe, ref(lena.AuthIdentifier()), ref(omar.AuthIdentifier()), other, ref("999999"), ref("lena"), ref(""), models.UserRef{})

	if len(found) != 2 || found[ref(lena.AuthIdentifier())].Name != "Lena" || found[ref(omar.AuthIdentifier())].Name != "Omar" {
		t.Errorf("found %v, want Lena and Omar", found)
	}
	if got := queries.Load(); got != 1 {
		t.Errorf("it took %d queries", got)
	}
	if found := find(t, client, describe, other); len(found) != 0 || queries.Load() != 1 {
		t.Errorf("found %v among the users of another kind", found)
	}
}

func TestTheUserModelNeedsAKey(t *testing.T) {
	t.Parallel()
	type keyless struct{ testapp.User }
	if _, err := people.NewUsers("user", func(struct{ auth.Authenticatable }) people.Person { return people.Person{} }); err == nil {
		t.Error("a model without an ID gave no error")
	}
	if _, err := people.NewUsers("user", func(keyless) people.Person { return people.Person{} }); err != nil {
		t.Errorf("a model with an embedded ID: %v", err)
	}
}

func TestLabel(t *testing.T) {
	t.Parallel()
	for want, person := range map[string]people.Person{
		"Lena":              {Ref: ref("7"), Name: " Lena ", Email: "lena@example.test"},
		"lena@example.test": {Ref: ref("7"), Name: "  ", Email: "lena@example.test"},
		"#7":                {Ref: ref("7")},
	} {
		if got := person.Label(); got != want {
			t.Errorf("got %q, want %q", got, want)
		}
	}
}
