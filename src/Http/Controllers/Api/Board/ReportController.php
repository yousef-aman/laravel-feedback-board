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
use YousefAman\FeedbackBoard\Support\ReopenedByReporter;

final class ReportController
{
    use AnswersWithReport;

    public function show(FeedbackItem $feedbackReport): JsonResponse
    {
        return $this->answer($feedbackReport);
    }

    public function status(Request $request, FeedbackItem $feedbackReport, TransitionStatus $transition): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(FeedbackStatus::class)],
            'shown' => ['required', Rule::enum(FeedbackStatus::class)],
        ]);

        try {
            $transition->handle($feedbackReport, FeedbackStatus::from($data['status']), FeedbackBoard::user(), shown: FeedbackStatus::from($data['shown']));
        } catch (ReopenedByReporter) {
            throw Refusal::because('reopened', __('feedback-board::feedback-board.answer.move_refused', ['id' => $feedbackReport->id]), $this->document($feedbackReport));
        } catch (LockTimeoutException) {
            throw Refusal::because('busy', __('feedback-board::feedback-board.outcomes.busy'), $this->document($feedbackReport));
        }

        return $this->answer($feedbackReport);
    }

    public function priority(Request $request, FeedbackItem $feedbackReport, SetPriority $set): JsonResponse
    {
        $data = $request->validate(['priority' => ['present', 'nullable', Rule::enum(FeedbackPriority::class)]]);
        $set->handle($feedbackReport, FeedbackPriority::tryFrom((string) $data['priority']), FeedbackBoard::user());

        return $this->answer($feedbackReport);
    }

    public function assignee(Request $request, FeedbackItem $feedbackReport, AssignFeedback $assign): JsonResponse
    {
        $data = $request->validate(['assignee' => ['present', 'nullable', 'in:me']]);
        $assign->handle($feedbackReport, $data['assignee'] === null ? null : FeedbackBoard::user(), FeedbackBoard::user());

        return $this->answer($feedbackReport);
    }
}
