<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use YousefAman\FeedbackBoard\Actions\ReplyToFeedback;
use YousefAman\FeedbackBoard\Api\Once;
use YousefAman\FeedbackBoard\Api\ReporterDocuments;
use YousefAman\FeedbackBoard\Enums\AuthorRole;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;

final class ReplyController
{
    use AuthorizesFeedbackUser;

    /** Answers to "Did this fix the problem?" included. */
    public const PER_MINUTE = 20;

    public function store(Request $request, FeedbackItem $report, ReplyToFeedback $reply, AttachmentStorage $storage): JsonResponse
    {
        $user = FeedbackBoard::user();
        // The gate alone also lets developers through.
        abort_unless($report->isReportedBy($user), 403);
        $this->authorizeFeedback('reply', $report);

        // The file is first: a refused one also leaves an image-only reply without its content.
        $data = $request->validate([
            'file' => ['nullable', ...$storage->imageRules()],
            'body' => ['nullable', 'string', 'max:16000', 'required_without:file'],
        ], ['body.required_without' => __('feedback-board::feedback-board.composer.empty')]);

        // One transaction, so a reply never exists without its image.
        $id = Once::create($request, 'reply:'.$report->id, fn (): int => DB::transaction(function () use ($data, $report, $reply, $storage, $user): int {
            $comment = $reply->handle($report, (string) ($data['body'] ?? ''), $user, AuthorRole::Reporter);

            if (isset($data['file'])) {
                $storage->store($data['file'], $report, $comment);
            }

            return $comment->id;
        }));

        return response()->json(['data' => ['comment_id' => $id, 'report' => ReporterDocuments::report($report->refresh(), $user)]], 201)
            ->header('Cache-Control', 'no-store');
    }
}
