// Package api holds what every part of the JSON API shares.
package api

import (
	"encoding/json/jsontext"
	"encoding/json/v2"
	"fmt"
	"time"

	"go.laravel.com/web"
)

func Answer(document any) *web.Response {
	return write(map[string]any{"data": document})
}

// write replaces broken UTF-8 from an old row, where the framework would fail.
func write(body any) *web.Response {
	text, err := json.Marshal(body, jsontext.AllowInvalidUTF8(true), json.Deterministic(true))
	if err != nil {
		return web.Fail(fmt.Errorf("api: writing an answer: %w", err))
	}

	return web.JSON(jsontext.Value(text))
}

// Time is written with +00:00, as the API promises an offset, and not with Go's Z.
type Time time.Time

func (t Time) String() string {
	return time.Time(t).UTC().Format("2006-01-02T15:04:05-07:00")
}

func (t Time) MarshalText() ([]byte, error) {
	return []byte(t.String()), nil
}
