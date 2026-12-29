<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Enums;

use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\PlainText;

/** How a text was written. The column is null for a plain one, as for every text from before 1.6. */
enum TextFormat: string
{
    case Plain = 'plain';
    case Markdown = 'markdown';

    /**
     * What a new text writes. An app that has not run the migration keeps a formatted one as plain text.
     *
     * @return array<string, mixed>
     */
    public function columns(string $column, ?string $text): array
    {
        return match (true) {
            $this === self::Plain || $text === null => [$column => $text],
            FeedbackItem::storesFormats() => [$column => $text, $column.'_format' => $this],
            default => [$column => PlainText::of($text)],
        };
    }

    public function plain(?string $text): string
    {
        return $this === self::Markdown ? PlainText::of((string) $text) : (string) $text;
    }
}
