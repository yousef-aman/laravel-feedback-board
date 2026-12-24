package people

import (
	"context"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"fmt"
	"reflect"
	"strings"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

type Users[U auth.Authenticatable] struct {
	kind     models.RefText // the value of every *_type column
	describe func(user U) Person
	key      reflect.Type
}

func NewUsers[U auth.Authenticatable](kind string, describe func(user U) Person) (*Users[U], error) {
	user := reflect.TypeFor[U]()
	if user.Kind() != reflect.Struct {
		return nil, fmt.Errorf("people: the user model must be a struct, not %s", user)
	}
	id, ok := user.FieldByName("ID")
	if !ok {
		return nil, fmt.Errorf("people: %s has no ID field, so its users can't be found by key", user)
	}

	return &Users[U]{kind: models.RefText(kind), describe: describe, key: id.Type}, nil
}

func (u *Users[U]) Current(ctx context.Context) *Person {
	if auth.ID(ctx) == "" {
		return nil
	}
	user := userOf[U](ctx)
	if user == nil {
		return nil
	}
	person := u.person(*user)

	return &person
}

func (u *Users[U]) SignIn(ctx context.Context, ref models.UserRef) (context.Context, error) {
	key, ok := u.keyOf(ref)
	if !ok {
		return auth.WithUser[U](ctx, nil), nil
	}
	user, err := model.Find[U](ctx, key)
	if db.IsNotFound(err) {
		return auth.WithUser[U](ctx, nil), nil
	}
	if err != nil {
		return nil, fmt.Errorf("people: finding user %s: %w", ref.ID, err)
	}

	return auth.WithUser(ctx, &user), nil
}

// userOf gives nil for someone of another user type of the app. The framework tells it by a panic alone.
func userOf[U any](ctx context.Context) *U {
	defer func() {
		raised := recover()
		if text, _ := raised.(string); raised != nil && !strings.HasPrefix(text, "auth: this route's authentication logs in ") {
			panic(raised)
		}
	}()

	return auth.User[U](ctx)
}

func (u *Users[U]) Find(ctx context.Context, refs []models.UserRef) (map[models.UserRef]Person, error) {
	keys := make([]any, 0, len(refs))
	for _, ref := range refs {
		if key, ok := u.keyOf(ref); ok {
			keys = append(keys, key)
		}
	}
	found := make(map[models.UserRef]Person, len(keys))
	if len(keys) == 0 {
		return found, nil
	}

	users, err := model.Query[U]().FindMany(ctx, keys)
	if err != nil {
		return nil, fmt.Errorf("people: finding %d users: %w", len(keys), err)
	}
	for _, user := range users {
		person := u.person(user)
		found[person.Ref] = person
	}

	return found, nil
}

func (u *Users[U]) person(user U) Person {
	person := u.describe(user)
	person.Ref = models.UserRef{Type: u.kind, ID: models.RefText(user.AuthIdentifier())}

	return person
}

func (u *Users[U]) keyOf(ref models.UserRef) (any, bool) {
	if ref.Type != u.kind {
		return nil, false
	}

	return parseKey(u.key, string(ref.ID))
}

// parseKey goes through JSON, as numbers, texts and UUIDs can all be read from a JSON string.
func parseKey(typ reflect.Type, text string) (any, bool) {
	quoted, err := jsontext.AppendQuote(nil, text)
	if err != nil {
		return nil, false
	}
	key := reflect.New(typ)
	if err := json.Unmarshal(quoted, key.Interface(), json.StringifyNumbers(true)); err != nil {
		return nil, false
	}

	return key.Elem().Interface(), true
}
