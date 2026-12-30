<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Actions;

use YousefAman\FeedbackBoard\Support\FeedbackDatabase;
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Models\{FeedbackAgentKey, FeedbackItem, FeedbackPreparedReply};
use YousefAman\FeedbackBoard\Support\{OutcomeReplyLock, OutcomeReplyProblem};

class PrepareOutcomeReply
{
    public function __construct(private DiscardOutcomeReply $discard) {}

    public function handle(FeedbackItem $item, FeedbackStatus $outcome, string $body, FeedbackAgentKey $key, ?string $commit = null, bool $replaceApproved = false): FeedbackPreparedReply
    {
        return OutcomeReplyLock::run((int) $item->id, function () use ($item, $outcome, $body, $key, $commit, $replaceApproved) {
            $fresh = FeedbackItem::findOrFail($item->id);

            if (! $fresh->status->isOpen()) {
                FeedbackPreparedReply::active()->where('feedback_item_id', $fresh->id)->get()
                    ->each(fn (FeedbackPreparedReply $r) => $this->discard->discard($r));

                throw OutcomeReplyProblem::notOpen($fresh);
            }

            return FeedbackDatabase::transaction(function () use ($fresh, $outcome, $body, $key, $commit, $replaceApproved) {
                $active = FeedbackPreparedReply::active()->where('feedback_item_id', $fresh->id)->get();
                if (! $replaceApproved && $active->contains(fn (FeedbackPreparedReply $r) => $r->state === PreparedReplyState::Approved)) {
                    throw OutcomeReplyProblem::approvedExists($fresh);
                }
                $active->each(fn (FeedbackPreparedReply $r) => $this->discard->discard($r));

                return FeedbackPreparedReply::create([
                    'feedback_item_id' => $fresh->id,
                    'outcome' => $outcome,
                    'body' => $body,
                    'state' => PreparedReplyState::Draft,
                    'commit_sha' => $commit,
                    'agent_key_id' => $key->id,
                    'agent_key_name' => $key->name,
                    'prepared_by_type' => $key->owner_type,
                    'prepared_by_id' => $key->owner_id,
                ]);
            });
        });
    }
}
