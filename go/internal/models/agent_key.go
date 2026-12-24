package models

import (
	"slices"
	"time"

	"go.laravel.com/model"
)

type AgentKey struct {
	model.Model

	ID         int64
	Owner      UserRef `db:",embed"`
	Name       string
	KeyHash    string
	Level      Level
	LastUsedAt *time.Time
	CreatedAt  time.Time
	UpdatedAt  time.Time
}

func (AgentKey) TableName() string { return "feedback_agent_keys" }

func (l Level) AtLeast(lowest Level) bool {
	return l.rank() >= lowest.rank()
}

func (l Level) AtMost(highest Level) Level {
	return Levels[min(l.rank(), highest.rank())]
}

// rank takes a level that this version doesn't know for the lowest one.
func (l Level) rank() int {
	return max(0, slices.Index(Levels, l))
}
