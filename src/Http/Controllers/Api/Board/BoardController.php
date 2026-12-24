<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api\Board;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use YousefAman\FeedbackBoard\Actions\TransitionStatus;
use YousefAman\FeedbackBoard\Api\BoardDocuments;
use YousefAman\FeedbackBoard\Api\Refusal;
use YousefAman\FeedbackBoard\Enums\FeedbackStatus;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;
use YousefAman\FeedbackBoard\Support\ReopenedByReporter;

final class BoardController
{
    use AuthorizesFeedbackUser;

    public function show(): JsonResponse
    {
        $this->authorizeBoard();

        return $this->board();
    }

    public function move(Request $request, TransitionStatus $transition): JsonResponse
    {
        $this->authorizeBoard();

        $data = $request->validate([
            'report' => ['required', 'integer'],
            'status' => ['required', Rule::enum(FeedbackStatus::class)],
            'shown' => ['required', Rule::enum(FeedbackStatus::class)],
        ]);

        $report = FeedbackItem::findOrFail($data['report']);
        $this->authorizeFeedback('transition', $report);

        try {
            $transition->handle($report, FeedbackStatus::from($data['status']), FeedbackBoard::user(), shown: FeedbackStatus::from($data['shown']));
        } catch (ReopenedByReporter) {
            throw Refusal::because('reopened', __('feedback-board::feedback-board.answer.move_refused', ['id' => $report->id]), $this->document());
        } catch (LockTimeoutException) {
            throw Refusal::because('busy', __('feedback-board::feedback-board.agents.busy'), $this->document());
        }

        return $this->board();
    }

    /** The board's page asks for the first; the board on it for the second. */
    private function authorizeBoard(): void
    {
        $this->authorizeFeedback('viewAny', FeedbackItem::class);
        $this->authorizeFeedback('feedback-board.manage');
    }

    private function board(): JsonResponse
    {
        return response()->json(['data' => $this->document()]);
    }

    /** @return array<string, mixed> */
    private function document(): array
    {
        return BoardDocuments::board(FeedbackBoard::user());
    }
}
