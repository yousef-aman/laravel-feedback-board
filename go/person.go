package feedbackboard

import (
	"go.laravel.com/auth"
	"go.laravel.com/lang"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
)

// User is the app's user model, which says who a user is on the board:
//
//	func (u User) FeedbackPerson() feedbackboard.Person {
//		return feedbackboard.Person{Name: u.Name, Email: u.Email, Developer: u.IsAdmin}
//	}
//
// A user who gets mail reads it in their own language if the model also has the
// method PreferredLocale() string, as the app's other mail does.
type User interface {
	auth.Authenticatable
	// FeedbackPerson is called for each request, so new rights count at once.
	FeedbackPerson() Person
}

// Person is a user as the board shows them.
type Person struct {
	// Name is what developers see. Reporters see no names.
	Name string
	// Email is optional. It gets the person's mail, and stands in for an empty
	// Name.
	Email string
	// Developer gives access to the board, with the reports of everyone.
	Developer bool
	// CannotReport takes the report form away from a user, who still sees the
	// reports they sent before.
	CannotReport bool
}

func describe[U User](user U) people.Person {
	person := user.FeedbackPerson()
	locale := ""
	if reader, ok := any(&user).(lang.Localized); ok {
		locale = reader.PreferredLocale()
	}

	return people.Person{
		Name:      person.Name,
		Email:     person.Email,
		Developer: person.Developer,
		MayReport: !person.CannotReport,
		Locale:    locale,
	}
}
