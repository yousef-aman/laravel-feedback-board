<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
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

        return response()->json(['data' => ReporterDocuments::reports(FeedbackBoard::user())->map(ReporterDocuments::row(...))]);
    }

    public function show(FeedbackItem $report): JsonResponse
    {
        $user = FeedbackBoard::user();
        // The gate alone also lets developers through.
        abort_unless($report->isReportedBy($user), 403);
        $this->authorizeFeedback('view', $report);

        return response()->json(['data' => ReporterDocuments::report($report, $user)])->header('Cache-Control', 'no-store');
    }
}
