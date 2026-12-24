// Package pin signs the query that keeps a page's requests in the page's language and to its user.
package pin

import (
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"net/http"
	"net/url"
	"regexp"

	"go.laravel.com/crypt"
	"go.laravel.com/lang"
	"go.laravel.com/web"
)

const digestLength = 16

var localePattern = regexp.MustCompile(`^[A-Za-z0-9_@-]{1,35}$`)

type pin struct {
	locale string
	// user is a digest, so that an address does not say who opened the page.
	user string
}

type contextKey struct{}

func Query(ctx context.Context, userID string) (string, error) {
	keys, err := appKeys(ctx)
	if err != nil {
		return "", err
	}
	page := pin{locale: lang.Locale(ctx), user: digest(userID, keys[0])}

	return "locale=" + url.QueryEscape(page.locale) + "&user=" + page.user + "&signature=" + page.signature(keys[0]), nil
}

// Carry signs the query of a request afresh, as its key may be an old one. A request without a query gets none.
func Carry(ctx context.Context, userID string) (string, error) {
	if from(ctx) == nil {
		return "", nil
	}

	return Query(ctx, userID)
}

// Allows is true for a request without a pin, which does not say whose page it came from.
func Allows(ctx context.Context, userID string) (bool, error) {
	page := from(ctx)
	if page == nil {
		return true, nil
	}
	keys, err := appKeys(ctx)
	if err != nil {
		return false, err
	}

	return anyKey(keys, page.user, func(key []byte) string { return digest(userID, key) }), nil
}

func IsLocale(text string) bool {
	return localePattern.MatchString(text)
}

// verify returns nil for a query without any part of a pin.
func verify(ctx context.Context, query url.Values) (*pin, error) {
	locale, hasLocale := query["locale"]
	user, hasUser := query["user"]
	signature, hasSignature := query["signature"]
	if !hasLocale && !hasUser && !hasSignature {
		return nil, nil
	}
	if len(locale) != 1 || len(user) != 1 || len(signature) != 1 || !IsLocale(locale[0]) {
		return nil, refused()
	}

	keys, err := appKeys(ctx)
	if err != nil {
		return nil, err
	}
	page := pin{locale: locale[0], user: user[0]}
	if !anyKey(keys, signature[0], page.signature) {
		return nil, refused()
	}

	return &page, nil
}

func refused() error {
	return &web.Error{Status: http.StatusForbidden}
}

func from(ctx context.Context) *pin {
	page, _ := ctx.Value(contextKey{}).(*pin)

	return page
}

func (p pin) signature(key []byte) string {
	return sum("feedback-board.pin|"+p.locale+"|"+p.user, key)
}

func digest(userID string, key []byte) string {
	return sum("feedback-board.pin-user|"+userID, key)[:digestLength]
}

func sum(message string, key []byte) string {
	mac := hmac.New(sha256.New, key)
	mac.Write([]byte(message))

	return hex.EncodeToString(mac.Sum(nil))
}

func anyKey(keys [][]byte, given string, expected func(key []byte) string) bool {
	for _, key := range keys {
		if hmac.Equal([]byte(expected(key)), []byte(given)) {
			return true
		}
	}

	return false
}

// appKeys returns the current key first, then the old ones: a page may be older than the key.
func appKeys(ctx context.Context) ([][]byte, error) {
	encrypter, err := crypt.From(ctx)
	if err != nil {
		return nil, fmt.Errorf("pin: signing needs the app's key: %w", err)
	}

	return encrypter.Keys(), nil
}
