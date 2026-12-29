<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\Ui;

/** Where the editor for formatted texts is, and what it says: `EditorConfig` in ui/core/editor.ts. */
final class EditorConfig
{
    private const STRINGS = [
        'label' => 'editor.label',
        'bold' => 'editor.bold',
        'italic' => 'editor.italic',
        'heading' => 'editor.heading',
        'numbered' => 'editor.numbered',
        'bullets' => 'editor.bullets',
        'link' => 'editor.link',
        'link_address' => 'editor.link_address',
        'link_save' => 'outcomes.save',
        'link_remove' => 'editor.link_remove',
        'image' => 'composer.attach_image',
        'remove_image' => 'composer.remove_image',
    ];

    /**
     * Null as long as the columns for formatted texts are missing: every field stays a plain one.
     *
     * @return array{url: string, strings: array<string, string>}|null
     */
    public static function build(): ?array
    {
        return FeedbackItem::storesFormats() ? [
            'url' => Ui::scriptUrl('editor'),
            'strings' => array_map(fn (string $key) => __("feedback-board::feedback-board.{$key}"), self::STRINGS),
        ] : null;
    }
}
