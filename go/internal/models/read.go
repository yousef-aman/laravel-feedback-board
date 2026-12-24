package models

import (
	"time"

	"go.laravel.com/model"
)

// Read without a report is the developer's first visit to the board.
type Read struct {
	model.Model

	ID       int64
	ReportID *int64  `db:"feedback_item_id"`
	Reader   UserRef `db:",embed"`
	ReadAt   time.Time
}

func (Read) TableName() string { return "feedback_reads" }
