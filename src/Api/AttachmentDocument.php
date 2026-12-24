<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use YousefAman\FeedbackBoard\Models\FeedbackAttachment;

final class AttachmentDocument
{
    /** @return array{id: int, name: string, url: string, image: bool, size: ?int, created_at: ?string} */
    public static function of(FeedbackAttachment $attachment): array
    {
        return [
            'id' => $attachment->id,
            'name' => $attachment->original_name,
            'url' => $attachment->url(),
            'image' => $attachment->isImage(),
            'size' => $attachment->size,
            'created_at' => $attachment->created_at?->toIso8601String(),
        ];
    }
}
