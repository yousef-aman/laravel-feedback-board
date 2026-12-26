<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api\Board;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use YousefAman\FeedbackBoard\Actions\TransitionStatus;
use YousefAman\FeedbackBoard\Api\Answer;
use YousefAman\FeedbackBoard\Api\BoardDocuments;
use YousefAman\FeedbackBoard\Api\Refusal;
use YousefAman\FeedbackBoard\Enums\FeedbackStatus;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\BoardPlace;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;
use YousefAman\FeedbackBoard\Support\ReopenedByReporter;

final class BoardController
{
    use AuthorizesFeedbackUser;

    public function show(): JsonResponse
    {
        return $this->board();
    }

    public function move(Request $request, TransitionStatus $transition): JsonResponse
    {
        $data = $request->validate([
            'report' => ['required', 'integer'],
            'status' => ['required', Rule::enum(FeedbackStatus::class)],
            'shown' => ['required', Rule::enum(FeedbackStatus::class)],
            'above' => ['nullable', 'integer'],
            'below' => ['nullable', 'integer'],
        ]);
        $place = BoardPlace::between(...array_map(fn (string $card) => isset($data[$card]) ? (int) $data[$card] : null, ['above', 'below']));

        $report = FeedbackItem::findOrFail($data['report']);
        $this->authorizeFeedback('transition', $report);

        try {
            $transition->handle($report, FeedbackStatus::from($data['status']), FeedbackBoard::user(), shown: FeedbackStatus::from($data['shown']), place: $place);
        } catch (ReopenedByReporter) {
            throw Refusal::because('reopened', __('feedback-board::feedback-board.answer.move_refused', ['id' => $report->id]), $this->document());
        } catch (LockTimeoutException) {
            throw Refusal::because('busy', __('feedback-board::feedback-board.agents.busy'), $this->document());
        }

        return $this->board();
    }

    private function board(): JsonResponse
    {
        return Answer::of($this->document());
    }

    /** @return array<string, mixed> */
    private function document(): array
    {
        return BoardDocuments::board(FeedbackBoard::user());
    }
}
