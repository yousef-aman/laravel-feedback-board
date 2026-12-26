// Package testapp is a small app with the board installed, for the package's own tests.
package testapp

import (
	"cmp"
	"context"
	"flag"
	"net/http"
	"net/http/httptest"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"testing"
	"testing/fstest"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/mysql"
	"go.laravel.com/db/postgres"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/routing"
	"go.laravel.com/str"
	"go.laravel.com/web"
	"go.laravel.com/webtest"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/mcp"
)

// URL is the address of the app outside a request.
const URL = "https://app.test"

var views = fstest.MapFS{
	"home.html": {Data: []byte(`<!doctype html><title>Home</title>{{ feedbackBoard }}`)},
}

// The transactions of two tests that both keep a visit end in a deadlock on MySQL, so there one test runs at a time.
func init() {
	if strings.HasPrefix(os.Getenv("DATABASE_URL"), "mysql") {
		testing.Init()
		if err := flag.Set("test.parallel", "1"); err != nil {
			panic(err)
		}
	}
}

// New uses SQLite, or the database of the variable DATABASE_URL.
func New(t testing.TB, with ...laraveltest.Option) *laraveltest.Client {
	t.Helper()

	return start(t, cmp.Or(os.Getenv("DATABASE_URL"), "sqlite::memory:"), append([]laraveltest.Option{laraveltest.RefreshDatabase}, with...))
}

// NewIsolated is for requests at the same time and for changed tables, as New keeps a test in one transaction.
func NewIsolated(t testing.TB, with ...laraveltest.Option) *laraveltest.Client {
	t.Helper()
	database := "sqlite:" + filepath.Join(t.TempDir(), "test.sqlite")
	if server := os.Getenv("DATABASE_URL"); server != "" {
		database = createDatabase(t, server)
	}
	client := start(t, database, with)
	client.Command("migrate").AssertSuccessful()

	return client
}

// createDatabase gives the address of an empty database on the server, which lasts as long as the test.
func createDatabase(t testing.TB, server string) string {
	t.Helper()
	address, err := url.Parse(server)
	if err != nil {
		t.Fatal(err)
	}
	name := "test_" + strings.ToLower(str.Random(16))
	address.Path = "/"
	if strings.HasPrefix(address.Scheme, "postgres") {
		address.Path = "/postgres"
	}
	admin := start(t, address.String(), nil)
	do := func(statement string) {
		if _, err := db.Exec(context.WithoutCancel(admin.Context()), statement); err != nil {
			t.Fatal(err)
		}
	}
	do("create database " + name)
	t.Cleanup(func() { do("drop database " + name) })
	address.Path = "/" + name

	return address.String()
}

func start(t testing.TB, databaseURL string, with []laraveltest.Option) *laraveltest.Client {
	t.Helper()

	return laraveltest.New(t, laravel.Options{
		Drivers:    []db.Driver{sqlite.Driver, mysql.Driver, postgres.Driver},
		Migrations: []db.Migration{createUsersTable},
		Packages:   []laravel.Package{feedbackboard.New[User](withServer)},
		Views:      views,
		Middleware: func(m *laravel.Middleware, _ *config.Config) {
			m.Web.Append(auth.Session[User]{})
		},
		Routes: laravel.Routes{
			Web: func(route *routing.Router, _ *config.Config) {
				route.Get("/", func(*web.Request) *web.Response { return web.View("home", nil) })
				route.Get("/login", func(*web.Request) *web.Response { return web.Text("Sign in") }).Name("login")
			},
		},
	}, append([]laraveltest.Option{
		laraveltest.Env(map[string]string{"APP_NAME": "Acme", "APP_URL": URL, "DATABASE_URL": databaseURL}),
		laraveltest.FakeDisk("local"),
	}, with...)...)
}

func Configure(change func(cfg *feedbackboard.Config)) laraveltest.Option {
	return laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Packages = []laravel.Package{feedbackboard.New[User](withServer, change)}
	})
}

// TimeLeft keeps how long the context of the latest change still lasted, or 0 when it had no end.
func TimeLeft(left *time.Duration) laraveltest.Option {
	return laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.QueryListener = func(ctx context.Context, query db.ExecutedQuery) {
			if strings.HasPrefix(query.SQL, "select") || !strings.Contains(query.SQL, "feedback_") {
				return
			}
			*left = 0
			if deadline, ok := ctx.Deadline(); ok {
				*left = time.Until(deadline)
			}
		}
	})
}

// RemoteDisk is the disk "remote", whose files are on a server.
func RemoteDisk(t testing.TB, serve http.HandlerFunc) laraveltest.Option {
	t.Helper()
	server := httptest.NewServer(serve)
	t.Cleanup(server.Close)

	return laraveltest.OptionFunc(func(_ testing.TB, options *laravel.Options) {
		options.Configure = func(cfg *config.Config, _ *config.Env) {
			cfg.Filesystems.Disks["remote"] = config.S3Disk{
				Bucket: "files", Region: "us-east-1", Endpoint: server.URL, PathStyle: true,
				Credentials: config.AWSCredentials{AccessKeyID: "key", SecretAccessKey: "secret"},
			}
		}
	})
}

// withServer lets a test enable the server for agents.
func withServer(cfg *feedbackboard.Config) {
	cfg.MCP.Server = mcp.Server
}

// CreateReport adds what the given report leaves out.
func CreateReport(t testing.TB, client *laraveltest.Client, reporter *User, report models.Report) models.Report {
	t.Helper()

	report.Project = "default"
	report.Reporter = reporter.Ref()
	report.Title = cmp.Or(report.Title, "Save fails")
	report.Type = cmp.Or(report.Type, models.TypeBug)
	report.Status = cmp.Or(report.Status, models.StatusNew)
	if err := model.Create(client.Context(), &report); err != nil {
		t.Fatal(err)
	}

	return report
}

// CreateComment adds what the given comment leaves out. A comment may have no author.
func CreateComment(t testing.TB, client *laraveltest.Client, author *User, comment models.Comment) models.Comment {
	t.Helper()

	role := models.RoleReporter
	if author != nil {
		comment.Author = author.Ref()
		if author.IsDeveloper {
			role = models.RoleDeveloper
		}
	}
	comment.AuthorRole = cmp.Or(comment.AuthorRole, role)
	comment.Body = cmp.Or(comment.Body, "One more thing")
	if err := model.Create(client.Context(), &comment); err != nil {
		t.Fatal(err)
	}

	return comment
}

// CreateUser calls a user without a name Lena.
func CreateUser(t testing.TB, client *laraveltest.Client, user User) *User {
	t.Helper()

	user.Name = cmp.Or(user.Name, "Lena")
	user.Email = cmp.Or(user.Email, "lena@example.test")
	if err := model.Create(client.Context(), &user); err != nil {
		t.Fatal(err)
	}

	return &user
}

var document = regexp.MustCompile(`(?s)<script type="application/json">(.*?)</script>`)

// Document is what a page hands to its screen or to the button.
func Document(t testing.TB, page *webtest.Response) string {
	t.Helper()

	found := document.FindStringSubmatch(page.Body)
	if found == nil {
		t.Fatalf("the page has no document:\n%s", page.Body)
	}

	return found[1]
}

// FilesURL is where the answer to a new report says that its files go.
func FilesURL(created *webtest.Response) string {
	return created.JSON[struct {
		Data struct {
			Attachments struct {
				URL string `json:"url"`
			} `json:"attachments"`
		} `json:"data"`
	}]().Data.Attachments.URL
}

func StoredFiles(t testing.TB, client *laraveltest.Client) []string {
	t.Helper()

	var files []string
	for file, err := range client.Disk("local").AllFiles(client.Context(), "") {
		if err != nil {
			t.Fatal(err)
		}
		files = append(files, file)
	}

	return files
}
