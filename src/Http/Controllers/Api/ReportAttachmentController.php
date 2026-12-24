<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Api\Refusal;
use YousefAman\FeedbackBoard\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;

final class ReportAttachmentController
{
    public const WINDOW_MINUTES = 30;

    public const PER_MINUTE = 60;

    public function store(Request $request, AttachmentStorage $storage, string $report): JsonResponse
    {
        $user = app(FeedbackBoard::class)->resolveUser()['user'] ?? null;
        $item = FeedbackItem::query()->findOrFail($report);

        abort_unless($item->isReportedBy($user), 403);

        if ($item->created_at->lt(now()->subMinutes(self::WINDOW_MINUTES))) {
            throw Refusal::because('expired', 'The window for adding files to this report has closed.');
        }

        $data = $request->validate(['file' => ['required', ...$storage->allowedRules()]]);
        $attachment = $storage->add($data['file'], $item);

        return response()->json(['data' => [
            'id' => $attachment->id,
            'name' => $attachment->original_name,
            'size' => $attachment->size,
        ]], 201);
    }
}
