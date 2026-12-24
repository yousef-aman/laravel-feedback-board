package models

import (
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
