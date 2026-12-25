package testapp

import (
	"context"
	"strconv"

	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/schema"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
)

type User struct {
	model.Model

	ID           int64
	Name         string
	Email        string
	Password     string
	IsDeveloper  bool
	CannotReport bool
	Locale       string
}

func (u User) AuthIdentifier() string  { return strconv.FormatInt(u.ID, 10) }
func (u User) AuthPassword() string    { return u.Password }
func (User) AuthRememberToken() string { return "" }

func (u User) PreferredLocale() string { return u.Locale }

func (u User) FeedbackPerson() feedbackboard.Person {
	return feedbackboard.Person{Name: u.Name, Email: u.Email, Developer: u.IsDeveloper, CannotReport: u.CannotReport}
}

// Ref is how the board's tables know the user.
func (u User) Ref() models.UserRef {
	return models.UserRef{Type: "user", ID: models.RefText(u.AuthIdentifier())}
}

var createUsersTable = db.Migration{
	Name: "2026_01_01_000000_create_users_table",
	Run: func(ctx context.Context) error {
		return schema.Create(ctx, "users", func(table *schema.Blueprint) {
			table.ID()
			table.String("name")
			table.String("email")
			table.String("password")
			table.Boolean("is_developer")
			table.Boolean("cannot_report")
			table.String("locale")
		})
	},
}
