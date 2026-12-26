<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Api\Answer;
use YousefAman\FeedbackBoard\Api\NewComment;
use YousefAman\FeedbackBoard\Api\ReporterDocuments;
use YousefAman\FeedbackBoard\Enums\AuthorRole;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;

final class ReplyController
{
    use AuthorizesFeedbackUser;

    /** Answers to "Did this fix the problem?" included. */
    public const PER_MINUTE = 20;

    public function store(Request $request, FeedbackItem $feedbackReport, NewComment $new): JsonResponse
    {
        $user = FeedbackBoard::user();
        // The gate alone also lets developers through.
        abort_unless($feedbackReport->isReportedBy($user), 403);
        $this->authorizeFeedback('reply', $feedbackReport);

        $comment = $new->store($request, $feedbackReport, AuthorRole::Reporter);

        return Answer::of(['comment_id' => $comment->id, 'report' => ReporterDocuments::report($feedbackReport->refresh(), $user)], 201);
    }
}
