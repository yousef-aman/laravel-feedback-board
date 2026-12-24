package reports

import (
	"context"

	laravel "go.laravel.com"
	"go.laravel.com/db"
	"go.laravel.com/event"
)

// tell dispatches an event after the commit. A listener that fails keeps no other event from being heard.
func tell(ctx context.Context, happened any) error {
	return db.AfterCommit(ctx, func(ctx context.Context) error {
		if err := event.Dispatch(ctx, happened); err != nil {
			laravel.Report(ctx, err)
		}

		return nil
	})
}
