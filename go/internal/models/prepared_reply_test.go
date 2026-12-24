package models

import (
	"testing"
	"time"
)

func TestAFingerprintCoversWhatADeveloperSees(t *testing.T) {
	t.Parallel()
	shown := PreparedReply{
		ID: 3, State: ReplyApproved, Outcome: StatusResolved, Body: "Fixed.", ImagePath: new("5/after.png"),
		ApprovedBy: UserRef{Type: "user", ID: "7"},
	}
	if got := shown.Fingerprint(); len(got) != 64 || got != shown.Fingerprint() {
		t.Errorf("the fingerprint is %q", got)
	}

	for name, change := range map[string]func(reply *PreparedReply){
		"another reply":                func(reply *PreparedReply) { reply.ID = 4 },
		"another state":                func(reply *PreparedReply) { reply.State = ReplyDraft },
		"another outcome":              func(reply *PreparedReply) { reply.Outcome = StatusClosed },
		"another text":                 func(reply *PreparedReply) { reply.Body = "Fixed" },
		"another image":                func(reply *PreparedReply) { reply.ImagePath = new("5/before.png") },
		"no image":                     func(reply *PreparedReply) { reply.ImagePath = nil },
		"another approver":             func(reply *PreparedReply) { reply.ApprovedBy.ID = "8" },
		"an approver of another table": func(reply *PreparedReply) { reply.ApprovedBy.Type = "admin" },
		// The text ends where the image begins, wherever that is.
		"a text that runs into the image": func(reply *PreparedReply) {
			reply.Body, reply.ImagePath = `Fixed." "5/after.png`, nil
		},
	} {
		changed := shown
		change(&changed)
		if changed.Fingerprint() == shown.Fingerprint() {
			t.Errorf("%s has the same fingerprint", name)
		}
	}

	unseen := shown
	unseen.CommitSHA, unseen.ApprovedAt, unseen.UpdatedAt = new("a94a8fe"), new(time.Now()), time.Now()
	if unseen.Fingerprint() != shown.Fingerprint() {
		t.Error("a change that nobody sees gives another fingerprint")
	}
}
