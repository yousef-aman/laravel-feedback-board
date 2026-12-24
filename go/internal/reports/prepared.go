package reports

import (
	"context"
	"errors"
	"fmt"
	"slices"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/cache"
	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/people"
)

// Problem says why a prepared reply can't be changed or sent. An agent reads it as it is.
type Problem string

func (p Problem) Error() string { return string(p) }

const (
	ProblemEnded          Problem = "The report has ended, so it takes no prepared reply."
	ProblemApprovedExists Problem = "The report already has an approved reply."
	ProblemNotWaiting     Problem = "This reply is no longer waiting."
	ProblemChanged        Problem = "This reply changed since it was shown. Review it again."
	ProblemHasImage       Problem = "A reply with an image is approved on the board only."
	ProblemOnlyDraft      Problem = "The reply is a draft; a person has to approve it first."
	ProblemApproverGone   Problem = "The person who approved this reply may no longer manage the board."
)

// PreparedReplies lets one person or agent at a time change the replies of a report. The others wait, and get a
// [cache.LockTimeoutError] in the end. Shown is always the fingerprint of the reply that the person saw.
type PreparedReplies struct {
	Enabled bool
	People  people.Directory
}

// Waiting finds the reply that a developer can send, or nil.
func (p PreparedReplies) Waiting(ctx context.Context, report models.Report) (*models.PreparedReply, error) {
	if !p.Enabled || !report.Status.Open() {
		return nil, nil
	}

	return NewestWaiting(ctx, report.ID)
}

// NewestWaiting is nil for a report without a prepared reply that waits.
func NewestWaiting(ctx context.Context, reportID int64) (*models.PreparedReply, error) {
	waiting, err := waitingReplies(ctx, reportID)
	if err != nil || len(waiting) == 0 {
		return nil, err
	}

	return &waiting[0], nil
}

// ApprovedFixes are the replies that wait until their fix is live.
func ApprovedFixes(ctx context.Context) ([]models.PreparedReply, error) {
	approved, err := model.Query[models.PreparedReply]().
		WhereEq("state", models.ReplyApproved).
		WhereEq("outcome", models.StatusResolved).
		OrderBy("id").
		Get(ctx)
	if err != nil {
		return nil, fmt.Errorf("reports: finding the approved replies: %w", err)
	}

	return approved, nil
}

// AgentReply is what an agent wrote for the reporter of a report that it finished.
type AgentReply struct {
	Outcome models.Status
	Body    string
	Commit  *string
	// Replace is for an agent that was told to replace a reply that a person has approved.
	Replace bool
}

// Prepare keeps the reply as a draft, in place of the one before it.
func (p PreparedReplies) Prepare(ctx context.Context, reportID int64, key models.AgentKey, written AgentReply) (*models.PreparedReply, error) {
	reply := &models.PreparedReply{
		ReportID:     reportID,
		Outcome:      written.Outcome,
		Body:         written.Body,
		State:        models.ReplyDraft,
		CommitSHA:    written.Commit,
		AgentKeyID:   &key.ID,
		AgentKeyName: key.Name,
		PreparedBy:   key.Owner,
	}
	err := changeReplies(ctx, reportID, func(ctx context.Context, report *models.Report) error {
		waiting, err := waitingReplies(ctx, reportID)
		if err != nil {
			return err
		}
		approved := slices.ContainsFunc(waiting, func(reply models.PreparedReply) bool { return reply.State == models.ReplyApproved })
		if report.Status.Open() && approved && !written.Replace {
			return ProblemApprovedExists
		}
		for i := range waiting {
			if err := discard(ctx, &waiting[i]); err != nil {
				return err
			}
		}
		if !report.Status.Open() {
			return ProblemEnded
		}

		return model.Create(ctx, reply)
	})
	if err != nil {
		return nil, err
	}

	return reply, nil
}

func (p PreparedReplies) Edit(ctx context.Context, reply models.PreparedReply, shown, body string, editor models.UserRef) error {
	return changeReply(ctx, reply, &shown, func(ctx context.Context, _ *models.Report, reply *models.PreparedReply) error {
		if err := model.Update(ctx, reply, db.Values{"body": body}); err != nil {
			return err
		}
		if reply.State != models.ReplyApproved {
			return nil
		}

		// The approval was for the other text.
		return approve(ctx, reply, editor, models.ViaBoard)
	})
}

// Approve keeps the reply until the fix is live, and starts the work on a report that nobody had started on.
func (p PreparedReplies) Approve(ctx context.Context, reply models.PreparedReply, shown string, approver models.UserRef, via models.Via) error {
	return changeReply(ctx, reply, &shown, func(ctx context.Context, report *models.Report, reply *models.PreparedReply) error {
		if err := approve(ctx, reply, approver, via); err != nil || reply.Outcome != models.StatusResolved {
			return err
		}

		return changeStatus(ctx, report, models.StatusInProgress, approver, 0)
	})
}

// Send approves the reply that the person saw, and sends it.
func (p PreparedReplies) Send(ctx context.Context, reply models.PreparedReply, shown string, approver models.UserRef, via models.Via) error {
	return changeReply(ctx, reply, &shown, func(ctx context.Context, report *models.Report, reply *models.PreparedReply) error {
		if err := approve(ctx, reply, approver, via); err != nil {
			return err
		}

		return p.send(ctx, report, reply, via)
	})
}

// Release sends what a person approved before.
func (p PreparedReplies) Release(ctx context.Context, reply models.PreparedReply, via models.Via) error {
	return changeReply(ctx, reply, nil, func(ctx context.Context, report *models.Report, reply *models.PreparedReply) error {
		if reply.State != models.ReplyApproved {
			return ProblemOnlyDraft
		}

		return p.send(ctx, report, reply, via)
	})
}

func (p PreparedReplies) Discard(ctx context.Context, reply models.PreparedReply, shown string) error {
	return changeReply(ctx, reply, &shown, func(ctx context.Context, _ *models.Report, reply *models.PreparedReply) error {
		return discard(ctx, reply)
	})
}

// ReturnToDraft takes back what was approved through an agent's key, and counts it.
func (p PreparedReplies) ReturnToDraft(ctx context.Context, keyID int64) (int64, error) {
	approved := func() *model.Builder[models.PreparedReply] {
		return model.Query[models.PreparedReply]().
			WhereEq("agent_key_id", keyID).
			WhereEq("state", models.ReplyApproved).
			WhereEq("approved_via", models.ViaTerminal)
	}
	replies, err := approved().Get(ctx)
	if err != nil {
		return 0, fmt.Errorf("reports: finding the approvals of key %d: %w", keyID, err)
	}

	var returned int64
	for _, reply := range replies {
		err := withReplyLock(ctx, reply.ReportID, func(ctx context.Context) error {
			changed, err := approved().WhereEq("id", reply.ID).Update(ctx, draft())
			returned += changed

			return err
		})
		if _, busy := errors.AsType[*cache.LockTimeoutError](err); busy {
			// Not wrapped, as the framework reports no timeout of a lock.
			laravel.Report(ctx, fmt.Errorf("reports: reply %d stays approved: %v", reply.ID, err))

			continue
		}
		if err != nil {
			return returned, fmt.Errorf("reports: returning reply %d to a draft: %w", reply.ID, err)
		}
	}

	return returned, nil
}

// send needs a reply that is approved, on a report that is open.
func (p PreparedReplies) send(ctx context.Context, report *models.Report, reply *models.PreparedReply, via models.Via) error {
	author := reply.ApprovedBy
	// Asked again here, as the right may be gone since the approval.
	found, err := p.People.Find(ctx, []models.UserRef{author})
	if err != nil {
		return err
	}
	if !found[author].Developer {
		if err := model.Update(ctx, reply, draft()); err != nil {
			return err
		}

		return ProblemApproverGone
	}

	comment := &models.Comment{
		ReportID:   report.ID,
		Author:     author,
		AuthorRole: models.RoleDeveloper,
		Body:       reply.Body,
	}
	if image := reply.Image(); image != nil {
		comment.Attachments = []models.Attachment{*image}
	}
	if err := addComment(ctx, report, comment, true); err != nil {
		return err
	}
	if err := changeStatus(ctx, report, reply.Outcome, author, comment.ID); err != nil {
		return err
	}

	values := noImage()
	values["state"] = models.ReplySent
	values["feedback_comment_id"] = comment.ID
	values["sent_via"] = via
	values["sent_at"] = date.Now(ctx)
	if reply.Outcome == models.StatusResolved {
		// The numbers of the board know a resolution by its moment.
		values["sent_at"] = *report.ResolvedAt
	}

	return model.Update(ctx, reply, values)
}

func approve(ctx context.Context, reply *models.PreparedReply, approver models.UserRef, via models.Via) error {
	// Nobody sees an image in a terminal.
	if via == models.ViaTerminal && reply.ImagePath != nil {
		return ProblemHasImage
	}

	return model.Update(ctx, reply, db.Values{
		"state":        models.ReplyApproved,
		"approved_by":  approver,
		"approved_via": via,
		"approved_at":  date.Now(ctx),
	})
}

func draft() db.Values {
	return db.Values{"state": models.ReplyDraft, "approved_by": models.UserRef{}, "approved_via": nil, "approved_at": nil}
}

// noImage also ends the upload that an agent may have started.
func noImage() db.Values {
	return db.Values{
		"image_disk": nil, "image_path": nil, "image_name": nil, "image_mime": nil, "image_size": nil,
		"upload_token_hash": nil, "upload_expires_at": nil,
	}
}

func discardWaiting(ctx context.Context, reportID int64) error {
	waiting, err := waitingReplies(ctx, reportID)
	if err != nil {
		return err
	}
	for i := range waiting {
		if err := discard(ctx, &waiting[i]); err != nil {
			return err
		}
	}

	return nil
}

func discard(ctx context.Context, reply *models.PreparedReply) error {
	image := reply.Image()
	values := noImage()
	values["state"] = models.ReplyDiscarded
	if err := model.Update(ctx, reply, values); err != nil || image == nil {
		return err
	}

	return removeAfterCommit(ctx, *image)
}

// waitingReplies has the newest first. There is one at most, unless something else wrote the rows.
func waitingReplies(ctx context.Context, reportID int64) ([]models.PreparedReply, error) {
	return model.Query[models.PreparedReply]().
		WhereEq("feedback_item_id", reportID).
		WhereIn("state", models.WaitingReplies).
		OrderByDesc("id").
		Get(ctx)
}

// changeReply gives work the reply and its open report as they are now. Shown is nil when nobody had to see the reply.
func changeReply(ctx context.Context, reply models.PreparedReply, shown *string, work func(ctx context.Context, report *models.Report, reply *models.PreparedReply) error) error {
	return changeReplies(ctx, reply.ReportID, func(ctx context.Context, report *models.Report) error {
		reply, err := model.Find[models.PreparedReply](ctx, reply.ID)
		if err != nil {
			return err
		}
		if !reply.State.Waiting() {
			return ProblemNotWaiting
		}
		if shown != nil && *shown != reply.Fingerprint() {
			return ProblemChanged
		}
		if !report.Status.Open() {
			if err := discard(ctx, &reply); err != nil {
				return err
			}

			return ProblemEnded
		}

		return work(ctx, report, &reply)
	})
}

// changeReplies saves what work has written even if it ends in a [Problem].
func changeReplies(ctx context.Context, reportID int64, work func(ctx context.Context, report *models.Report) error) error {
	var problem error
	err := withReplyLock(ctx, reportID, func(ctx context.Context) error {
		return change(ctx, reportID, func(ctx context.Context, report *models.Report) error {
			err := work(ctx, report)
			if found, ok := errors.AsType[Problem](err); ok {
				problem = found

				return nil
			}

			return err
		})
	})
	if err != nil {
		return err
	}

	return problem
}

func withReplyLock(ctx context.Context, reportID int64, work func(ctx context.Context) error) error {
	lock := cache.Lock(fmt.Sprintf("feedback-board:prepared:%d", reportID), 10*time.Second)

	return lock.BlockRun(ctx, 5*time.Second, work)
}
