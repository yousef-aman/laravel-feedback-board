<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api\Board;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Actions\ApproveOutcomeReply;
use YousefAman\FeedbackBoard\Actions\DiscardOutcomeReply;
use YousefAman\FeedbackBoard\Actions\EditOutcomeReply;
use YousefAman\FeedbackBoard\Actions\SendOutcomeReply;
use YousefAman\FeedbackBoard\Api\Refusal;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Http\Controllers\Api\Board\Concerns\AnswersWithReport;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Models\FeedbackPreparedReply;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;
use YousefAman\FeedbackBoard\Support\OutcomeReplyProblem;
use YousefAman\FeedbackBoard\Support\PreparedReplies;

final class PreparedReplyController
{
    use AnswersWithReport;
    use AuthorizesFeedbackUser;

    public function send(Request $request, FeedbackItem $report, SendOutcomeReply $send): JsonResponse
    {
        return $this->act($request, $report, fn (FeedbackPreparedReply $reply, string $seen) => $send->handle($reply, 'board', FeedbackBoard::user(), $seen));
    }

    public function approve(Request $request, FeedbackItem $report, ApproveOutcomeReply $approve): JsonResponse
    {
        return $this->act($request, $report, fn (FeedbackPreparedReply $reply, string $seen) => $approve->handle($reply, FeedbackBoard::user(), 'board', $seen));
    }

    public function edit(Request $request, FeedbackItem $report, EditOutcomeReply $edit): JsonResponse
    {
        return $this->act($request, $report, fn (FeedbackPreparedReply $reply, string $seen, string $body) => $edit->handle($reply, $body, FeedbackBoard::user(), $seen));
    }

    public function discard(Request $request, FeedbackItem $report, DiscardOutcomeReply $discard): JsonResponse
    {
        return $this->act($request, $report, fn (FeedbackPreparedReply $reply, string $seen) => $discard->handle($reply, $seen));
    }

    /** @param  Closure(FeedbackPreparedReply, string, string): mixed  $do  given the reply, the fingerprint the screen showed and the new text */
    private function act(Request $request, FeedbackItem $report, Closure $do): JsonResponse
    {
        $this->authorizeFeedback('feedback-board.manage');

        $data = $request->validate([
            'fingerprint' => ['required', 'string'],
            'body' => ['nullable', 'string'], // the action checks the rest
        ]);

        try {
            $do(PreparedReplies::waiting($report) ?? throw OutcomeReplyProblem::notActive(), $data['fingerprint'], (string) ($data['body'] ?? ''));
        } catch (OutcomeReplyProblem $problem) {
            $code = PreparedReplies::refusal($problem);

            throw Refusal::because($code, __('feedback-board::feedback-board.outcomes.'.$code), $this->document($report));
        } catch (LockTimeoutException) {
            throw Refusal::because('busy', __('feedback-board::feedback-board.outcomes.busy'), $this->document($report));
        }

        return $this->answer($report);
    }
}
