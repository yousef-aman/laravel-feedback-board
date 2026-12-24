package events

// Created is dispatched when someone sent a report.
type Created struct {
	ReportID int64
}
