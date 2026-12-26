package pin_test

import (
	"maps"
	"net/url"
	"regexp"
	"strings"
	"testing"

	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/webtest"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/pin"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/testapp"
)

const reportsPath = "/feedback-board/api/v1/reports"

var report = map[string]any{"type": "bug", "title": "Save fails"}

// signed is the query of a page that the app made for a user.
func signed(t *testing.T, client *laraveltest.Client, user *testapp.User, locale string) url.Values {
	t.Helper()
	text, err := pin.Query(lang.WithLocale(client.Context(), locale), user.AuthIdentifier())
	if err != nil {
		t.Fatal(err)
	}
	query, err := url.ParseQuery(text)
	if err != nil {
		t.Fatal(err)
	}

	return query
}

func send(client *laraveltest.Client, query url.Values) *webtest.Response {
	return client.PostJSON(reportsPath+"?"+query.Encode(), report)
}

func addFile(client *laraveltest.Client, address string) *webtest.Response {
	return client.WithHeader("Accept", "application/json").Upload(address, nil, webtest.FakeImage("file", "a.png", 1, 1))
}

func assertLocale(t *testing.T, client *laraveltest.Client, want string) {
	t.Helper()
	stored, err := model.Query[models.Report]().OrderByDesc("id").First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	if got := stored.Meta.V.Locale; got != want {
		t.Errorf("the request ran in %q, want %q", got, want)
	}
}

func TestARequestRunsInTheLanguageOfItsPage(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	user := testapp.CreateUser(t, client, testapp.User{})
	lena := client.ActingAs(user)

	for _, locale := range []string{"ar", "sr@latin", "pt_BR"} {
		send(lena, signed(t, client, user, locale)).AssertCreated()
		assertLocale(t, client, locale)
	}

	plain := lena.PostJSON(reportsPath, report).AssertCreated()
	assertLocale(t, client, "en")
	if address := testapp.FilesURL(plain); strings.Contains(address, "?") {
		t.Errorf("a request without a query got %s", address)
	}
}

func TestTheQueryGoesOnToTheFiles(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	query := signed(t, client, lena, "ar")

	address := testapp.FilesURL(send(client.ActingAs(lena), query).AssertCreated())

	if _, carried, _ := strings.Cut(address, "?"); carried != "locale=ar&user="+query.Get("user")+"&signature="+query.Get("signature") {
		t.Errorf("the files go to %s", address)
	}
	addFile(client.ActingAs(lena), address).AssertCreated()
}

func TestTheAddressBehindAProxyMayChange(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})

	client.ActingAs(lena).PostJSON("https://other.test"+reportsPath+"?"+signed(t, client, lena, "ar").Encode(), report).AssertCreated()
}

func TestAChangedQueryIsRefused(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	query := signed(t, client, lena, "ar")
	without := func(keys ...string) url.Values {
		changed := maps.Clone(query)
		for _, key := range keys {
			delete(changed, key)
		}

		return changed
	}
	with := func(key string, values ...string) url.Values {
		changed := maps.Clone(query)
		changed[key] = values

		return changed
	}

	for name, changed := range map[string]url.Values{
		"another language":           with("locale", "fr"),
		"another user":               with("user", strings.Repeat("0", 16)),
		"another signature":          with("signature", strings.Repeat("0", 64)),
		"an empty signature":         with("signature", ""),
		"no language":                without("locale"),
		"no user":                    without("user"),
		"no signature":               without("signature"),
		"the language alone":         without("user", "signature"),
		"the user alone":             without("locale", "signature"),
		"the signature alone":        without("locale", "user"),
		"a language twice":           with("locale", "ar", "ar"),
		"a language that is a path":  signed(t, client, lena, "../ar"),
		"a language that is a novel": signed(t, client, lena, strings.Repeat("a", 36)),
	} {
		t.Run(name, func(t *testing.T) { send(client.ActingAs(lena), changed).AssertForbidden() })
	}

	client.AssertDatabaseEmpty("feedback_items")
}

func TestAPageMadeForSomeoneElse(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	lena := testapp.CreateUser(t, client, testapp.User{})
	yara := testapp.CreateUser(t, client, testapp.User{Email: "yara@example.test"})
	address := testapp.FilesURL(send(client.ActingAs(yara), signed(t, client, yara, "ar")).AssertCreated())
	_, yaras, _ := strings.Cut(address, "?")
	lenas := signed(t, client, lena, "ar").Encode()

	refused := map[string]any{"message": "Unauthenticated."}
	client.ActingAs(yara).WithHeader("Accept", "text/html").PostJSON(reportsPath+"?"+lenas, report).
		AssertUnauthorized().AssertExactJSON(refused)
	addFile(client.ActingAs(yara), strings.Replace(address, yaras, lenas, 1)).AssertUnauthorized().AssertExactJSON(refused)

	client.AssertDatabaseCount("feedback_items", 1)
	client.AssertDatabaseEmpty("feedback_attachments")
}

func TestTheQueryDoesNotSayWhoTheUserIs(t *testing.T) {
	t.Parallel()
	client := testapp.New(t)
	digest := func(app *laraveltest.Client, id int64) string {
		return signed(t, app, &testapp.User{ID: id}, "ar").Get("user")
	}

	first := digest(client, 1)
	if !regexp.MustCompile(`^[0-9a-f]{16}$`).MatchString(first) || digest(client, 1) != first {
		t.Errorf("user 1 is %q", first)
	}
	if digest(client, 2) == first {
		t.Error("two users have the same digest")
	}
	if digest(testapp.New(t, key("b")), 1) == first {
		t.Error("two apps have the same digest for user 1")
	}
}

func key(letter string, previous ...string) laraveltest.Option {
	var old []string
	for _, letter := range previous {
		old = append(old, strings.Repeat(letter, 32))
	}

	return laraveltest.Env(map[string]string{
		"APP_KEY":           strings.Repeat(letter, 32),
		"APP_PREVIOUS_KEYS": strings.Join(old, ","),
	})
}

func TestAPageFromBeforeTheKeyChanged(t *testing.T) {
	t.Parallel()
	before := testapp.New(t, key("a"))
	client := testapp.New(t, key("b", "c", "a"))
	lena := testapp.CreateUser(t, client, testapp.User{})
	old := signed(t, before, lena, "ar")

	address := testapp.FilesURL(send(client.ActingAs(lena), old).AssertCreated())
	if strings.Contains(address, old.Get("signature")) || strings.Contains(address, old.Get("user")) {
		t.Errorf("the files go to %s, which has the old key", address)
	}
	addFile(client.ActingAs(lena), address).AssertCreated()

	send(client.ActingAs(lena), signed(t, testapp.New(t, key("d")), lena, "ar")).AssertForbidden()
}
