<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Api\Answer;
use YousefAman\FeedbackBoard\Api\AttachmentDocument;
use YousefAman\FeedbackBoard\Api\Refusal;
use YousefAman\FeedbackBoard\Api\ReporterDocuments;
use YousefAman\FeedbackBoard\Enums\AuthorRole;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackComment;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;

/** The images after a comment's first, for its author: a reporter, or a developer with a reply or an internal note. */
final class CommentAttachmentController
{
    use AuthorizesFeedbackUser;

    public function store(Request $request, FeedbackComment $feedbackComment, AttachmentStorage $storage): JsonResponse
    {
        abort_unless(ReporterDocuments::isMine($feedbackComment, FeedbackBoard::user()), 403);

        // What the comment itself was allowed by.
        if ($feedbackComment->author_role === AuthorRole::Reporter) {
            $this->authorizeFeedback('reply', $feedbackComment->item);
        } else {
            $this->authorizeFeedback('viewAny', FeedbackItem::class);
            $this->authorizeFeedback('feedback-board.manage');
        }

        if ($feedbackComment->created_at->lt(now()->subMinutes(ReportAttachmentController::WINDOW_MINUTES))) {
            throw Refusal::because('expired', __('feedback-board::feedback-board.composer.images_failed'));
        }

        $data = $request->validate(['file' => ['required', ...$storage->imageRules()]]);

        return Answer::of(AttachmentDocument::of($storage->add($data['file'], $feedbackComment->item, $feedbackComment)), 201);
    }
}
