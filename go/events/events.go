// Package events holds what happens on the board, for an app's own listeners.
// Each event is dispatched once the change is saved:
//
//	laravel.Listen(func(ctx context.Context, e events.StatusChanged) error {
//		if e.To != events.StatusResolved {
//			return nil
//		}
//
//		return news.Announce(ctx, e.ReportID)
//	})
package events

// Replied is dispatched when a report got a comment: a reply that its reporter
// reads, or a note between developers.
type Replied struct {
	ReportID  int64
	CommentID int64
	// Internal is true for a note, which only developers may read.
	Internal bool
	// Quiet is true when another event of the same change tells about the
	// comment, such as the CommentID of a StatusChanged.
	Quiet bool
}

// StatusChanged is dispatched when a report got another status.
type StatusChanged struct {
	ReportID int64
	From     Status
	To       Status
	// ActorID is the key of the user who changed it.
	ActorID string
	// CommentID is the comment that was sent with the change, or 0.
	CommentID int64
}
