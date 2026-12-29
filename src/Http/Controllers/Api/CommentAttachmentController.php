<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Api\Answer;
use YousefAman\FeedbackBoard\Api\AttachmentDocument;
use YousefAman\FeedbackBoard\Api\Refusal;
use YousefAman\FeedbackBoard\Api\ReporterDocuments;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackComment;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;
use YousefAman\FeedbackBoard\Support\InlineImages;

/** The images after a comment's first, for its author: a reporter, or a developer with a reply or an internal note. */
final class CommentAttachmentController
{
    use AuthorizesFeedbackUser;

    public function store(Request $request, FeedbackComment $feedbackComment, AttachmentStorage $storage): JsonResponse
    {
        abort_unless(ReporterDocuments::isMine($feedbackComment, FeedbackBoard::user()), 403);

        $this->authorizeComment($feedbackComment);

        if (ReportAttachmentController::isOver($feedbackComment)) {
            throw Refusal::because('expired', __('feedback-board::feedback-board.composer.images_failed'));
        }

        $data = $request->validate(['file' => ['required', ...$storage->imageRules()], 'key' => InlineImages::RULES]);

        return Answer::of(AttachmentDocument::of($storage->add($data['file'], $feedbackComment->item, $feedbackComment, $data['key'] ?? null)), 201);
    }
}
