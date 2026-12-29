<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use YousefAman\FeedbackBoard\Models\FeedbackComment;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

/** A text after its author's edit: `EditedReport` and `EditedComment` in ui/core/contract.ts. */
final class TextDocument
{
    /** @return array<string, mixed> */
    public static function report(FeedbackItem $item): array
    {
        return [
            'id' => $item->id,
            'title' => $item->title,
            'description' => filled($item->description) ? $item->description : null,
            'format' => $item->descriptionFormat()->value,
            'edited_at' => ReporterDocuments::editedAt($item),
            'attachments' => ReporterDocuments::files($item)->map(AttachmentDocument::of(...))->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function comment(FeedbackComment $comment): array
    {
        return [
            'id' => $comment->id,
            'body' => $comment->body,
            'format' => $comment->bodyFormat()->value,
            'edited_at' => ReporterDocuments::editedAt($comment),
            'attachments' => $comment->attachments()->orderBy('id')->get()->map(AttachmentDocument::of(...))->all(),
        ];
    }
}
