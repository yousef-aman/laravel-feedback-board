<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api\Board\Concerns;

use Illuminate\Http\JsonResponse;
use YousefAman\FeedbackBoard\Api\Answer;
use YousefAman\FeedbackBoard\Api\DeveloperReportDocument;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\DeveloperReads;

/** A developer who is given a report has read it: only these answers mark one read. */
trait AnswersWithReport
{
    /** @return array<string, mixed> the report as it stands now; 404 when it is gone */
    private function document(FeedbackItem $report): array
    {
        $report->refresh();
        // Before the feed is loaded: a comment that lands in between counts as unread later.
        DeveloperReads::markRead($report, $user = FeedbackBoard::user());

        return DeveloperReportDocument::of($report, $user);
    }

    private function answer(FeedbackItem $report): JsonResponse
    {
        return Answer::of($this->document($report));
    }
}
