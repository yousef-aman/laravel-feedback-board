<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use YousefAman\FeedbackBoard\Support\FeedbackDatabase;
use YousefAman\FeedbackBoard\Enums\{AuthorRole, FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackPreparedReply};
use YousefAman\FeedbackBoard\Services\PendingFixImage;
use YousefAman\FeedbackBoard\Support\{OutcomeReplyLock, OutcomeReplyProblem};

class SendOutcomeReply
{
    public function __construct(
        private DiscardOutcomeReply $discard,
        private ReplyToFeedback $replyTo,
        private TransitionStatus $transition,
    ) {}

    public function handle(FeedbackPreparedReply $reply, string $via, ?Model $approver = null, ?string $expected = null): FeedbackComment
    {
        return OutcomeReplyLock::run((int) $reply->feedback_item_id, function () use ($reply, $via, $approver, $expected): FeedbackComment {
            $fresh = FeedbackPreparedReply::findOrFail($reply->getKey());
            if (! $fresh->state->isActive()) {
                throw OutcomeReplyProblem::notActive();
            }
            OutcomeReplyProblem::ensureUnchanged($fresh, $expected);
            // Nobody sees an image in a terminal; releasing a board approval passes no approver.
            if ($approver !== null && $via === 'terminal' && $fresh->hasImage()) {
                throw OutcomeReplyProblem::hasImage();
            }

            $item = $fresh->item()->firstOrFail();
            if (! $item->status->isOpen()) {
                $this->discard->discard($fresh);

                throw OutcomeReplyProblem::notOpen($item);
            }

            $person = $approver ?? ($fresh->state === PreparedReplyState::Approved ? $fresh->approvedBy : null);
            if ($approver === null && $fresh->state !== PreparedReplyState::Approved) {
                throw OutcomeReplyProblem::onlyDraft($item);
            }

            if (! $person instanceof Model || ! Gate::forUser($person)->allows('feedback-board.manage')) {
                $fresh->resetToDraft();

                throw OutcomeReplyProblem::approverGone();
            }

            $comment = FeedbackDatabase::transaction(function () use ($fresh, $item, $via, $approver, $person): ?FeedbackComment {
                // Somebody may have ended the report since the check above.
                $item->setRawAttributes($item->lockStored()->getAttributes(), true);
                if (! $item->status->isOpen()) {
                    return null;
                }
                // Ended and reopened since: that discarded the reply.
                if (! $fresh->refresh()->state->isActive()) {
                    throw OutcomeReplyProblem::notActive();
                }

                $columns = ['state' => PreparedReplyState::Sent, 'sent_via' => $via, 'sent_at' => now()];
                if ($approver !== null) {
                    $columns += [
                        'approved_by_type' => $approver->getMorphClass(),
                        'approved_by_id' => $approver->getKey(),
                        'approved_via' => $via,
                        'approved_at' => now(),
                    ];
                }
                $fresh->forceFill($columns)->save();

                $comment = $this->replyTo->handle($item, (string) $fresh->body, $person, AuthorRole::Developer, false, false);
                PendingFixImage::toAttachment($fresh, $comment);
                $fresh->forceFill(['feedback_comment_id' => $comment->id])->save();
                $this->transition->handle($item, $fresh->outcome, $person, $comment);
                if ($fresh->outcome === FeedbackStatus::Resolved) {
                    $fresh->forceFill(['sent_at' => $item->resolved_at ?? $fresh->sent_at])->save();
                }

                return $comment;
            });

            if ($comment === null) {
                // Ending the report may have discarded the reply already.
                $this->discard->discard($fresh->refresh());

                throw OutcomeReplyProblem::notOpen($item);
            }

            $reply->setRawAttributes($fresh->getAttributes(), true);

            return $comment;
        });
    }
}
