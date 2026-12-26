<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use YousefAman\FeedbackBoard\Api\Answer;
use YousefAman\FeedbackBoard\Api\ReporterDocuments;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;
use YousefAman\FeedbackBoard\Support\Ui;

final class MyReportsController
{
    use AuthorizesFeedbackUser;

    public function index(): JsonResponse
    {
        abort_if(Ui::reporterAccess() === null, 403);

        return Answer::of(ReporterDocuments::reports(FeedbackBoard::user())->map(ReporterDocuments::row(...))->all());
    }

    public function show(FeedbackItem $feedbackReport): JsonResponse
    {
        $user = FeedbackBoard::user();
        // The gate alone also lets developers through.
        abort_unless($feedbackReport->isReportedBy($user), 403);
        $this->authorizeFeedback('view', $feedbackReport);

        return Answer::of(ReporterDocuments::report($feedbackReport, $user));
    }
}
