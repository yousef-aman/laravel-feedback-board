<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use YousefAman\FeedbackBoard\Enums\PreparedReplyState;
use YousefAman\FeedbackBoard\Models\FeedbackPreparedReply;
use YousefAman\FeedbackBoard\Support\{OutcomeReplyLock, OutcomeReplyProblem};

class EditOutcomeReply
{
    public function handle(FeedbackPreparedReply $reply, string $body, Model $editor, ?string $expected = null): FeedbackPreparedReply
    {
        $body = trim($body);
        Validator::make(['body' => $body], [
            'body' => ['required', 'string', 'min:1', 'max:'.(int) config('feedback-board.mcp.reply_max_chars', 2000)],
        ])->validate();

        return OutcomeReplyLock::run((int) $reply->feedback_item_id, function () use ($reply, $body, $editor, $expected) {
            $fresh = FeedbackPreparedReply::findOrFail($reply->getKey());
            if (! $fresh->state->isActive()) {
                throw OutcomeReplyProblem::notActive();
            }
            OutcomeReplyProblem::ensureUnchanged($fresh, $expected);

            $fresh->body = $body;
            if ($fresh->state === PreparedReplyState::Approved) {
                $fresh->forceFill([
                    'approved_by_type' => $editor->getMorphClass(),
                    'approved_by_id' => $editor->getKey(),
                    'approved_via' => 'board',
                    'approved_at' => now(),
                ]);
            }
            $fresh->save();
            $reply->setRawAttributes($fresh->getAttributes(), true);

            return $reply;
        });
    }
}
