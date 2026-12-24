<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api\Board;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use YousefAman\FeedbackBoard\Actions\ReplyToFeedback;
use YousefAman\FeedbackBoard\Api\Once;
use YousefAman\FeedbackBoard\Enums\AuthorRole;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Http\Controllers\Api\Board\Concerns\AnswersWithReport;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;

final class CommentController
{
    use AnswersWithReport;
    use AuthorizesFeedbackUser;

    public function store(Request $request, FeedbackItem $report, ReplyToFeedback $reply, AttachmentStorage $storage): JsonResponse
    {
        $this->authorizeFeedback('feedback-board.manage');

        // The file is first: a refused one also leaves an image-only comment without its content.
        $data = $request->validate([
            'file' => ['nullable', ...$storage->imageRules()],
            'body' => ['nullable', 'string', 'max:16000', 'required_without:file'],
            'internal' => ['required', 'boolean'],
        ], ['body.required_without' => __('feedback-board::feedback-board.composer.empty')]);

        // One transaction, so a comment never exists without its image.
        $id = Once::create($request, 'comment:'.$report->id, fn (): int => DB::transaction(function () use ($data, $report, $reply, $storage): int {
            $comment = $reply->handle($report, (string) ($data['body'] ?? ''), FeedbackBoard::user(), AuthorRole::Developer, isInternal: (bool) $data['internal']);

            if (isset($data['file'])) {
                $storage->store($data['file'], $report, $comment);
            }

            return $comment->id;
        }));

        return response()->json(['data' => ['comment_id' => $id, 'report' => $this->document($report)]], 201)
            ->header('Cache-Control', 'no-store');
    }
}
