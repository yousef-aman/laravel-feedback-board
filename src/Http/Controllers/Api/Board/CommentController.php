<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api\Board;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Api\Answer;
use YousefAman\FeedbackBoard\Api\NewComment;
use YousefAman\FeedbackBoard\Enums\AuthorRole;
use YousefAman\FeedbackBoard\Http\Controllers\Api\Board\Concerns\AnswersWithReport;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

final class CommentController
{
    use AnswersWithReport;

    public function store(Request $request, FeedbackItem $feedbackReport, NewComment $new): JsonResponse
    {
        $comment = $new->store($request, $feedbackReport, AuthorRole::Developer);

        return Answer::of(['comment_id' => $comment->id, 'report' => $this->document($feedbackReport)], 201);
    }
}
