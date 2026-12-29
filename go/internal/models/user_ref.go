package models

import (
	"crypto/sha256"
	"database/sql/driver"
	"encoding/hex"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"fmt"
)

// UserRef is a user of the app. The zero UserRef is nobody, kept as NULL.
type UserRef struct {
	Type RefText
	ID   RefText
}

// NewUserRef is for a user of the type that the app stores beside its keys.
func NewUserRef(userType, id string) UserRef {
	return UserRef{Type: RefText(userType), ID: RefText(id)}
}

// Key names the user in an answer without giving away the type or the id.
func (u UserRef) Key() string {
	sum := sha256.Sum256([]byte(string(u.Type) + ":" + string(u.ID)))

	return hex.EncodeToString(sum[:])
}

type RefText string

func (t RefText) Value() (driver.Value, error) {
	if t == "" {
		return nil, nil
	}

	return string(t), nil
}

func (t *RefText) Scan(src any) error {
	switch src := src.(type) {
	case nil:
		*t = ""
	case string:
		*t = RefText(src)
	case []byte:
		*t = RefText(src)
	default:
		return fmt.Errorf("models: a user reference is text, but the column holds a %T", src)
	}

	return nil
}

func (t RefText) MarshalJSON() ([]byte, error) {
	if t == "" {
		return []byte("null"), nil
	}

	return json.Marshal(string(t))
}

// UnmarshalJSON takes a number too, as a row of the package for PHP holds the key of a user as one.
func (t *RefText) UnmarshalJSON(data []byte) error {
	if jsontext.Value(data).Kind() == jsontext.KindNumber {
		*t = RefText(data)

		return nil
	}

	return json.Unmarshal(data, (*string)(t))
}
