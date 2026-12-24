// Package once lets a request be sent again without doing its work again, as its answer can be lost on the way.
package once

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"regexp"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/cache"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/model"
	"go.laravel.com/web"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/api"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/texts"
)

const (
	rememberedFor = time.Hour
	wait          = 10 * time.Second
)

var usableKey = regexp.MustCompile(`^[\x21-\x7E]{1,200}$`)

type Guard struct {
	Texts *texts.Catalog
}

// Remember takes the key of what was made. It belongs into the transaction: listeners run after it, for as long as they like.
type Remember func(ctx context.Context, id int64) error

// Create runs create once for each person, purpose and Idempotency-Key, and gives a repeat what the first request made.
// Without a usable header it just runs. The purpose is "report", "reply:7" or "comment:7".
func (g Guard) Create[T any](r *web.Request, purpose string, create func(ctx context.Context, remember Remember) (*T, error)) (*T, error) {
	key := r.Header.Get("Idempotency-Key")
	if !usableKey.MatchString(key) {
		return create(r, func(context.Context, int64) error { return nil })
	}
	person := people.From(r).Ref
	hash := sha256.Sum256(fmt.Appendf(nil, "%s|%s|%s|%s", purpose, person.Type, person.ID, key))
	name := "feedback-board:once:" + hex.EncodeToString(hash[:])

	// The first request may have saved its work and still be busy with telling others.
	made, err := find[T](r, name)
	if err != nil || made != nil {
		return made, err
	}
	err = cache.Lock(name+":lock", leaseOf(r)).BlockRun(r, wait, func(ctx context.Context) error {
		if made, err = find[T](ctx, name); err != nil || made != nil {
			return err
		}
		made, err = create(ctx, func(ctx context.Context, id int64) error {
			return cache.Put(ctx, name, id, rememberedFor)
		})
		if err != nil {
			forget[T](ctx, name)
		}

		return err
	})
	if _, busy := errors.AsType[*cache.LockTimeoutError](err); busy {
		return nil, &api.Refusal{Code: "busy", Message: g.Texts.In(lang.Locale(r)).Get("agents.busy")}
	}
	if err != nil {
		return nil, err
	}

	return made, nil
}

// leaseOf is longer than the request may work: when it ends, a waiting repeat creates a second time.
func leaseOf(ctx context.Context) time.Duration {
	if deadline, ok := ctx.Deadline(); ok {
		return time.Until(deadline) + wait
	}

	return 5 * time.Minute
}

// find gives nil for a row that is gone or was never committed, too.
func find[T any](ctx context.Context, name string) (*T, error) {
	id, ok, err := cache.Get[int64](ctx, name)
	if err != nil || !ok {
		return nil, err
	}
	made, err := model.Find[T](db.Writer(ctx), id)
	if _, gone := errors.AsType[*db.NotFoundError](err); gone {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}

	return &made, nil
}

// forget is for work that was rolled back: on SQLite the next row, of anyone, gets the id that was remembered.
func forget[T any](ctx context.Context, name string) {
	forgetting, cancel := context.WithTimeout(context.WithoutCancel(ctx), wait)
	defer cancel()
	made, err := find[T](forgetting, name)
	if err == nil && made == nil {
		err = cache.Forget(forgetting, name)
	}
	if err != nil {
		laravel.Report(ctx, fmt.Errorf("once: forgetting a request that failed: %w", err))
	}
}
