package main

import (
	"context"
	"strconv"

	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/schema"

	feedbackboard "github.com/yousef-aman/laravel-feedback-board/go"
)

type User struct {
	model.Model

	ID            int64
	Name          string
	Email         string
	IsAdmin       bool
	Password      string  `json:"-"`
	RememberToken *string `json:"-"`
}

// FeedbackPerson is all that the board needs to know about a user.
func (u User) FeedbackPerson() feedbackboard.Person {
	return feedbackboard.Person{Name: u.Name, Email: u.Email, Developer: u.IsAdmin}
}

func (u User) AuthIdentifier() string {
	return strconv.FormatInt(u.ID, 10)
}

func (u User) AuthPassword() string {
	return u.Password
}

func (u User) AuthRememberToken() string {
	if u.RememberToken == nil {
		return ""
	}

	return *u.RememberToken
}

func createUsersTable(ctx context.Context) error {
	return schema.Create(ctx, "users", func(table *schema.Blueprint) {
		table.ID()
		table.String("name")
		table.String("email").Unique()
		table.Boolean("is_admin").Default(false)
		table.String("password").Default("")
		table.RememberToken()
		table.Timestamps()
	})
}

func seedUsers(ctx context.Context) error {
	_, err := db.Table("users").InsertOrIgnore(ctx,
		db.Values{"id": 1, "name": "Lena Hoffmann", "email": "lena@example.com", "is_admin": false},
		db.Values{"id": 2, "name": "Omar Haddad", "email": "omar@example.com", "is_admin": true},
	)

	return err
}
