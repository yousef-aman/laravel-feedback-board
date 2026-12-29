<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api\Board;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Actions\{EditLabels, SetDueDate, SetMember};
use YousefAman\FeedbackBoard\Api\{Answer, PlanDocuments};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Http\Controllers\Api\Board\Concerns\ChangesPlan;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

/** The due date, the labels and the members of a report. */
final class PlanController
{
    use ChangesPlan;

    public function team(): JsonResponse
    {
        return Answer::of(PlanDocuments::team(FeedbackBoard::user()));
    }

    public function due(Request $request, FeedbackItem $feedbackReport, SetDueDate $set): JsonResponse
    {
        $data = $request->validate(['due_on' => ['present', ...SetDueDate::RULES]]);
        $set->handle($feedbackReport, $data['due_on'], FeedbackBoard::user());

        return $this->answer($feedbackReport);
    }

    public function label(Request $request, FeedbackItem $feedbackReport, EditLabels $labels): JsonResponse
    {
        $data = $request->validate(['label' => ['required', 'integer'], 'on' => ['required', 'boolean']]);

        return $this->change($feedbackReport, fn () => $labels->put($feedbackReport, (int) $data['label'], (bool) $data['on']));
    }

    public function member(Request $request, FeedbackItem $feedbackReport, SetMember $set): JsonResponse
    {
        $data = $request->validate(['member' => ['required', 'string'], 'on' => ['required', 'boolean']]);

        return $this->change($feedbackReport, fn () => $set->handle($feedbackReport, $data['member'], (bool) $data['on'], FeedbackBoard::user()));
    }
}
