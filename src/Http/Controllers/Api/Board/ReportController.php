<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api\Board;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use YousefAman\FeedbackBoard\Actions\AssignFeedback;
use YousefAman\FeedbackBoard\Actions\SetPriority;
use YousefAman\FeedbackBoard\Actions\TransitionStatus;
use YousefAman\FeedbackBoard\Api\Refusal;
use YousefAman\FeedbackBoard\Enums\FeedbackPriority;
use YousefAman\FeedbackBoard\Enums\FeedbackStatus;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Http\Controllers\Api\Board\Concerns\AnswersWithReport;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;
use YousefAman\FeedbackBoard\Support\ReopenedByReporter;

final class ReportController
{
    use AnswersWithReport;
    use AuthorizesFeedbackUser;

    public function show(FeedbackItem $report): JsonResponse
    {
        $this->authorizeFeedback('feedback-board.manage');

        return $this->answer($report);
    }

    public function status(Request $request, FeedbackItem $report, TransitionStatus $transition): JsonResponse
    {
        $this->authorizeFeedback('feedback-board.manage');

        $data = $request->validate([
            'status' => ['required', Rule::enum(FeedbackStatus::class)],
            'shown' => ['required', Rule::enum(FeedbackStatus::class)],
        ]);

        try {
            $transition->handle($report, FeedbackStatus::from($data['status']), FeedbackBoard::user(), shown: FeedbackStatus::from($data['shown']));
        } catch (ReopenedByReporter) {
            throw Refusal::because('reopened', __('feedback-board::feedback-board.answer.move_refused', ['id' => $report->id]), $this->document($report));
        } catch (LockTimeoutException) {
            throw Refusal::because('busy', __('feedback-board::feedback-board.outcomes.busy'), $this->document($report));
        }

        return $this->answer($report);
    }

    public function priority(Request $request, FeedbackItem $report, SetPriority $set): JsonResponse
    {
        $this->authorizeFeedback('feedback-board.manage');

        $data = $request->validate(['priority' => ['present', 'nullable', Rule::enum(FeedbackPriority::class)]]);
        $set->handle($report, FeedbackPriority::tryFrom((string) $data['priority']), FeedbackBoard::user());

        return $this->answer($report);
    }

    public function assignee(Request $request, FeedbackItem $report, AssignFeedback $assign): JsonResponse
    {
        $this->authorizeFeedback('feedback-board.manage');

        $data = $request->validate(['assignee' => ['present', 'nullable', 'in:me']]);
        $assign->handle($report, $data['assignee'] === null ? null : FeedbackBoard::user(), FeedbackBoard::user());

        return $this->answer($report);
    }
}
