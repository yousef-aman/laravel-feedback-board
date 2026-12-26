package events

// Status is how far the work on a report is. The last three end it.
type Status string

// The statuses of a report.
const (
	StatusNew        Status = "new"
	StatusInReview   Status = "in_review"
	StatusInProgress Status = "in_progress"
	StatusResolved   Status = "resolved"
	StatusClosed     Status = "closed"
	StatusDeclined   Status = "declined"
)
