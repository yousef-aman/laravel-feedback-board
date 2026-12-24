package models

import "slices"

type Type string

const (
	TypeBug      Type = "bug"
	TypeFeature  Type = "feature"
	TypeQuestion Type = "question"
	TypeOther    Type = "other"
)

var Types = []Type{TypeBug, TypeFeature, TypeQuestion, TypeOther}

type Status string

const (
	StatusNew        Status = "new"
	StatusInReview   Status = "in_review"
	StatusInProgress Status = "in_progress"
	StatusResolved   Status = "resolved"
	StatusClosed     Status = "closed"
	StatusDeclined   Status = "declined"
)

var (
	Statuses     = []Status{StatusNew, StatusInReview, StatusInProgress, StatusResolved, StatusClosed, StatusDeclined}
	OpenStatuses = Statuses[:3:3]
)

func (s Status) Open() bool {
	return slices.Contains(OpenStatuses, s)
}

type Priority string

const (
	PriorityLow    Priority = "low"
	PriorityMedium Priority = "medium"
	PriorityHigh   Priority = "high"
	PriorityUrgent Priority = "urgent"
)

var Priorities = []Priority{PriorityLow, PriorityMedium, PriorityHigh, PriorityUrgent}

type Role string

const (
	RoleReporter  Role = "reporter"
	RoleDeveloper Role = "developer"
	RoleAI        Role = "ai"
)

type Action string

const (
	ActionCreated           Action = "created"
	ActionStatusChanged     Action = "status_changed"
	ActionReplied           Action = "replied"
	ActionAssigned          Action = "assigned"
	ActionPriorityChanged   Action = "priority_changed"
	ActionTypeChanged       Action = "type_changed"
	ActionReporterConfirmed Action = "reporter_confirmed"
	ActionReporterReopened  Action = "reporter_reopened"
)

// Answer is what the reporter said about the fix.
type Answer string

const (
	AnswerFixed    Answer = "fixed"
	AnswerNotFixed Answer = "not_fixed"
)

// Level is what an agent key may do. Each level includes the ones before it.
type Level string

const (
	LevelNotes  Level = "notes"
	LevelDrafts Level = "drafts"
	LevelSend   Level = "send"
)

var Levels = []Level{LevelNotes, LevelDrafts, LevelSend}

type ReplyState string

const (
	ReplyDraft     ReplyState = "draft"
	ReplyApproved  ReplyState = "approved"
	ReplySent      ReplyState = "sent"
	ReplyDiscarded ReplyState = "discarded"
)

var WaitingReplies = []ReplyState{ReplyDraft, ReplyApproved}

func (s ReplyState) Waiting() bool {
	return slices.Contains(WaitingReplies, s)
}

// Via is where a prepared reply was approved or sent.
type Via string

const (
	ViaBoard    Via = "board"
	ViaTerminal Via = "terminal"
	ViaCommand  Via = "command"
)
