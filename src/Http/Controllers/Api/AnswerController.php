<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Actions\AnswerResolvedReport;
use YousefAman\FeedbackBoard\Api\Answer;
use YousefAman\FeedbackBoard\Api\Refusal;
use YousefAman\FeedbackBoard\Api\ReporterDocuments;
use YousefAman\FeedbackBoard\Enums\ReporterAnswer;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;
use YousefAman\FeedbackBoard\Support\Utf8;

/** "Did this fix the problem?" */
final class AnswerController
{
    use AuthorizesFeedbackUser;

    public function store(Request $request, FeedbackItem $feedbackReport, AnswerResolvedReport $answer): JsonResponse
    {
        $user = FeedbackBoard::user();
        abort_unless($feedbackReport->isReportedBy($user), 403);
        $this->authorizeFeedback('answer', $feedbackReport);

        $data = $request->validate([
            'fixed' => ['required', 'boolean'],
            'asked_at' => ['required', 'date'],
            'note' => ['nullable', 'string', Utf8::RULE, 'max:16000'],
        ]);

        $recorded = $answer->handle(
            $feedbackReport,
            $data['fixed'] ? ReporterAnswer::Fixed : ReporterAnswer::NotFixed,
            $user,
            CarbonImmutable::parse($data['asked_at']),
            $data['note'] ?? null,
        );
        $document = ReporterDocuments::report($feedbackReport->refresh(), $user);

        if (! $recorded) {
            throw Refusal::because('late', __('feedback-board::feedback-board.answer.late'), $document);
        }

        return Answer::of($document);
    }
}
