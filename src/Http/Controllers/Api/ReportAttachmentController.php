<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use YousefAman\FeedbackBoard\Api\Refusal;
use YousefAman\FeedbackBoard\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;

final class ReportAttachmentController
{
    public const WINDOW_MINUTES = 30;

    public const PER_MINUTE = 60;

    public function store(Request $request, FeedbackItem $report, AttachmentStorage $storage): JsonResponse
    {
        $user = app(FeedbackBoard::class)->resolveUser()['user'] ?? null;

        abort_unless($report->isReportedBy($user), 403);

        if ($report->created_at->lt(now()->subMinutes(self::WINDOW_MINUTES))) {
            throw Refusal::because('expired', 'The window for adding files to this report has closed.');
        }

        $request->validate(['file' => ['required', ...$storage->allowedRules()]]);

        $attachment = DB::transaction(function () use ($request, $report, $storage) {
            // The row lock serialises concurrent uploads, so the count below cannot go stale.
            FeedbackItem::query()->whereKey($report->getKey())->lockForUpdate()->first();

            if ($report->attachments()->whereNull('feedback_comment_id')->count() >= $storage->maxFiles()) {
                throw ValidationException::withMessages([
                    'file' => __('feedback-board::feedback-board.form.max_files_reached', ['count' => $storage->maxFiles()]),
                ]);
            }

            return $storage->store($request->file('file'), $report);
        });

        return response()->json(['data' => [
            'id' => $attachment->id,
            'name' => $attachment->original_name,
            'size' => $attachment->size,
        ]], 201);
    }
}
