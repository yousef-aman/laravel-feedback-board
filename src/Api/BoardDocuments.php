<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use Illuminate\Database\Eloquent\Model;
use YousefAman\FeedbackBoard\Models\FeedbackAgentKey;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\BoardCards;
use YousefAman\FeedbackBoard\Support\BoardNumbers;

final class BoardDocuments
{
    /** @return array{reports: list<array<string, mixed>>, labels: list<array<string, mixed>>, numbers: array<string, ?int>} */
    public static function board(Model $developer): array
    {
        $cards = BoardCards::for($developer);

        return [
            'reports' => array_values($cards->items->map(fn (FeedbackItem $item) => self::card($cards, $item))->all()),
            'labels' => PlanDocuments::labels(),
            'numbers' => BoardNumbers::of($cards->items),
        ];
    }

    /** @return array{id: int, name: string, level: string, created_at: ?string, last_used_at: ?string} */
    public static function agentKey(FeedbackAgentKey $key): array
    {
        return [
            'id' => $key->id,
            'name' => $key->name,
            'level' => $key->agentLevel()->value,
            'created_at' => $key->created_at?->toIso8601String(),
            'last_used_at' => $key->last_used_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private static function card(BoardCards $cards, FeedbackItem $item): array
    {
        $card = $cards->card($item);

        return [
            'id' => $item->id,
            'type' => $item->type->value,
            'title' => $item->title,
            'status' => $item->status->value,
            'priority' => $item->priority?->value,
            'created_at' => $item->created_at?->toIso8601String(),
            'reporter' => $card['reporter'],
            'assignee' => $card['assignee'],
            'cover' => $card['cover'] === null ? null : AttachmentDocument::of($card['cover']),
            'replies' => (int) $item->replies_count,
            'internal' => (int) $item->internal_count,
            'attachments' => (int) $item->attachments_count,
            'news' => $card['news'],
            'answer' => $card['answer']?->value,
            'prepared' => (bool) ($item->has_prepared_reply ?? false),
            ...PlanDocuments::card($item),
        ];
    }
}
