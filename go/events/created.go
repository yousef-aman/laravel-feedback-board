package events

// Created is dispatched when someone sent a report.
type Created struct {
	// ReportID is the key of the report, as in the other events.
	ReportID int64
}
