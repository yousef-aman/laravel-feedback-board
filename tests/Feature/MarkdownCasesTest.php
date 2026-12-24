<?php

use YousefAman\FeedbackBoard\Support\Markdown;

/** The interface formats on its own; tests/ui/core/markdown.test.tsx reads the same file. */
it('formats the shared cases', function (string $markdown, string $html) {
    expect((string) Markdown::html($markdown))->toBe($html);
})->with(fn () => array_map(
    array_values(...),
    json_decode(file_get_contents(__DIR__.'/../contract/markdown.json'), true, flags: JSON_THROW_ON_ERROR),
));
