<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Actions;

use Illuminate\Database\Eloquent\Model;
use YousefAman\FeedbackBoard\Support\FeedbackDatabase;
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Models\FeedbackPreparedReply;
use YousefAman\FeedbackBoard\Support\{OutcomeReplyLock, OutcomeReplyProblem};

class ApproveOutcomeReply
{
    public function __construct(private DiscardOutcomeReply $discard, private TransitionStatus $transition) {}

    public function handle(FeedbackPreparedReply $reply, Model $approver, string $via, ?string $expected = null): FeedbackPreparedReply
    {
        $item = OutcomeReplyLock::run((int) $reply->feedback_item_id, function () use ($reply, $approver, $via, $expected) {
            $fresh = FeedbackPreparedReply::findOrFail($reply->getKey());
            if (! $fresh->state->isActive()) {
                throw OutcomeReplyProblem::notActive();
            }
            OutcomeReplyProblem::ensureUnchanged($fresh, $expected);
            if ($via === 'terminal' && $fresh->hasImage()) {
                throw OutcomeReplyProblem::hasImage();
            }
            $item = $fresh->item()->firstOrFail();
            if (! $item->status->isOpen()) {
                $this->discard->discard($fresh);

                throw OutcomeReplyProblem::notOpen($item);
            }

            $approved = $fresh->updateWaiting([
                'state' => PreparedReplyState::Approved,
                'approved_by_type' => $approver->getMorphClass(),
                'approved_by_id' => $approver->getKey(),
                'approved_via' => $via,
                'approved_at' => now(),
            ]);
            if (! $approved) {
                throw $item->refresh()->status->isOpen() ? OutcomeReplyProblem::notActive() : OutcomeReplyProblem::notOpen($item);
            }
            $reply->setRawAttributes($fresh->getAttributes(), true);

            return $item;
        });

        // After the lock: destination deliveries run after commit and must not wait on it.
        $waiting = [FeedbackStatus::New, FeedbackStatus::InReview];
        if ($reply->outcome === FeedbackStatus::Resolved && in_array($item->status, $waiting, true)) {
            FeedbackDatabase::transaction(function () use ($item, $approver, $waiting): void {
                // Somebody may have ended the report since the approval.
                if (in_array($item->lockStored()->status, $waiting, true)) {
                    $this->transition->handle($item, FeedbackStatus::InProgress, $approver);
                }
            });
        }

        return $reply;
    }
}
