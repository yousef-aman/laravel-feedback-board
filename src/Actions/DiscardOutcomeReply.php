<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Actions;

use YousefAman\FeedbackBoard\Enums\PreparedReplyState;
use YousefAman\FeedbackBoard\Models\FeedbackPreparedReply;
use YousefAman\FeedbackBoard\Services\PendingFixImage;
use YousefAman\FeedbackBoard\Support\OutcomeReplyLock;

class DiscardOutcomeReply
{
    public function handle(FeedbackPreparedReply $reply): void
    {
        OutcomeReplyLock::run((int) $reply->feedback_item_id, function () use ($reply): void {
            $fresh = FeedbackPreparedReply::find($reply->getKey());
            if ($fresh !== null && $fresh->state->isActive()) {
                $this->discard($fresh);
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
