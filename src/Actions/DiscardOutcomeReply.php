<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Actions;

use YousefAman\FeedbackBoard\Enums\PreparedReplyState;
use YousefAman\FeedbackBoard\Models\FeedbackPreparedReply;
use YousefAman\FeedbackBoard\Services\PendingFixImage;
use YousefAman\FeedbackBoard\Support\{OutcomeReplyLock, OutcomeReplyProblem};

class DiscardOutcomeReply
{
    public function handle(FeedbackPreparedReply $reply, ?string $expected = null): void
    {
        OutcomeReplyLock::run((int) $reply->feedback_item_id, function () use ($reply, $expected): void {
            $fresh = FeedbackPreparedReply::find($reply->getKey());
            if ($fresh !== null && $fresh->state->isActive()) {
                OutcomeReplyProblem::ensureUnchanged($fresh, $expected);
                $this->discard($fresh);
            } elseif ($expected !== null) {
                throw OutcomeReplyProblem::notActive();
            }
            $reply->refresh();
        });
    }

    // Callers already hold the report's prepared-reply lock.
    public function discard(FeedbackPreparedReply $reply): void
    {
        $reply->forceFill(['state' => PreparedReplyState::Discarded])->save();
        PendingFixImage::delete($reply);
    }
}
