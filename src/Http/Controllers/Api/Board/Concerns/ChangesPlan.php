<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api\Board\Concerns;

use Closure;
use Illuminate\Http\JsonResponse;
use YousefAman\FeedbackBoard\Api\{Answer, Refusal};
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\PlanProblem;

trait ChangesPlan
{
    use AnswersWithReport;

    private function change(FeedbackItem $report, Closure $change, int $status = 200): JsonResponse
    {
        try {
            $change();
        } catch (PlanProblem $problem) {
            throw Refusal::because('gone', $problem->getMessage(), $this->document($report));
        }

        return Answer::of($this->document($report), $status);
    }
}
