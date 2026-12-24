<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Illuminate\Support\Collection;
use YousefAman\FeedbackBoard\Enums\PreparedReplyState;
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Models\{FeedbackItem, FeedbackPreparedReply};

/** The replies agents prepared for a report, as a developer meets them. */
final class PreparedReplies
{
    /** The reply a developer may act on: none when the ceiling is off or the report is no longer open. */
    public static function waiting(FeedbackItem $item, array $with = []): ?FeedbackPreparedReply
    {
        if (! AgentAccess::outcomesOn() || ! $item->status->isOpen()) {
            return null;
        }

        return $item->preparedReply()->with($with)->first();
    }

    /** @return Collection<int, FeedbackPreparedReply> the replies sent into the report's thread, by comment id */
    public static function sent(FeedbackItem $item): Collection
    {
        if (! AgentAccess::outcomesOn()) {
            return collect();
        }

        return FeedbackPreparedReply::query()
            ->where('feedback_item_id', $item->id)
            ->where('state', PreparedReplyState::Sent->value)
            ->whereNotNull('feedback_comment_id')
            ->with('preparedBy')
            ->get()
            ->keyBy('feedback_comment_id');
    }

    /** What the developer is told: `gone`, `changed` or `approver_gone`, each the key of its text under `outcomes`. */
    public static function refusal(OutcomeReplyProblem $problem): string
    {
        return in_array($problem->reason, ['approver_gone', 'changed'], true) ? $problem->reason : 'gone';
    }
}
