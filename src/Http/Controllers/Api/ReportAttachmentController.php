<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Api\Answer;
use YousefAman\FeedbackBoard\Api\AttachmentDocument;
use YousefAman\FeedbackBoard\Api\Refusal;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackComment;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\InlineImages;

final class ReportAttachmentController
{
    public const WINDOW_MINUTES = 30;

    public const PER_MINUTE = 60;

    public function store(Request $request, AttachmentStorage $storage, string $report): JsonResponse
    {
        $item = FeedbackItem::query()->findOrFail($report);
        abort_unless($item->isReportedBy(FeedbackBoard::user()), 403);

        if (self::isOver($item)) {
            throw Refusal::because('expired', 'The window for adding files to this report has closed.');
        }

        $data = $request->validate(['file' => ['required', ...$storage->allowedRules()], 'key' => InlineImages::RULES]);
        $attachment = $storage->add($data['file'], $item, key: $data['key'] ?? null);

        return Answer::of(AttachmentDocument::of($attachment), 201);
    }

    /** Files come after their text: an edit opens the window again. */
    public static function isOver(FeedbackItem|FeedbackComment $text): bool
    {
        $edited = ($text->getAttributes()['edited_at'] ?? null) === null ? null : $text->edited_at;

        return ($edited ?? $text->created_at)->lt(now()->subMinutes(self::WINDOW_MINUTES));
    }
}
