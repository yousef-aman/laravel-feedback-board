package api

import (
	"net/http"

	"go.laravel.com/web"
)

// Refusal is for a change that something else made impossible. The screens word it by its code.
type Refusal struct {
	Code    string
	Message string
	// Data is the resource as it stands now. It may be missing.
	Data any
}

func (r *Refusal) Error() string   { return r.Message }
func (r *Refusal) StatusCode() int { return http.StatusConflict }

func (r *Refusal) Respond(*web.Request) *web.Response {
	body := map[string]any{"message": r.Message, "code": r.Code}
	if r.Data != nil {
		body["data"] = r.Data
	}

	return write(body).WithStatus(http.StatusConflict)
}
