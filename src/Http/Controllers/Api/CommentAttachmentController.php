<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use YousefAman\FeedbackBoard\Api\AttachmentDocument;
use YousefAman\FeedbackBoard\Api\Refusal;
use YousefAman\FeedbackBoard\Api\ReporterDocuments;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackComment;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;

/** The images after a comment's first, for its author: a reporter, or a developer with a reply or an internal note. */
final class CommentAttachmentController
{
    use AuthorizesFeedbackUser;

    public function store(Request $request, FeedbackComment $comment, AttachmentStorage $storage): JsonResponse
    {
        abort_unless(ReporterDocuments::isMine($comment, FeedbackBoard::user()), 403);
        $this->authorizeFeedback('reply', $comment->item);

        if ($comment->created_at->lt(now()->subMinutes(ReportAttachmentController::WINDOW_MINUTES))) {
            throw Refusal::because('expired', __('feedback-board::feedback-board.composer.images_failed'));
        }

        $request->validate(['file' => ['required', ...$storage->imageRules()]]);

        $attachment = DB::transaction(function () use ($request, $comment, $storage) {
            // The row lock serialises concurrent uploads, so the count below cannot go stale.
            FeedbackComment::query()->whereKey($comment->getKey())->lockForUpdate()->first();

            if ($comment->attachments()->count() >= $storage->maxFiles()) {
                throw ValidationException::withMessages([
                    'file' => __('feedback-board::feedback-board.form.max_files_reached', ['count' => $storage->maxFiles()]),
                ]);
            }

            return $storage->store($request->file('file'), $comment->item, $comment);
        });

        return response()->json(['data' => AttachmentDocument::of($attachment)], 201);
    }
}
