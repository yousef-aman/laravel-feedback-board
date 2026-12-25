package events

// Reopened is dispatched when a reporter answered that the problem of a
// resolved report is still there. The report has the status
// [StatusInReview] again.
type Reopened struct {
	ReportID int64
	// CommentID is the comment that says what is still wrong, or 0.
	CommentID int64
}
