<?php

use Illuminate\Support\Arr;
use YousefAman\FeedbackBoard\Api\AttachmentDocument;
use YousefAman\FeedbackBoard\Models\FeedbackAttachment;
use YousefAman\FeedbackBoard\Support\Markdown;
use YousefAman\FeedbackBoard\Support\PlainText;

function sharedCases(string $file): array
{
    return array_map(array_values(...), json_decode(file_get_contents(__DIR__.'/../contract/'.$file), true, flags: JSON_THROW_ON_ERROR));
}

/** The interface formats on its own; tests/ui/core/markdown.test.tsx reads the same file. */
it('formats the shared cases', function (string $markdown, string $html, array $attachments = []) {
    $files = array_map(fn (array $file) => (new FeedbackAttachment)->forceFill([
        'id' => $file['id'], 'inline_key' => $file['key'], 'original_name' => $file['name'], 'mime' => $file['image'] ? 'image/png' : 'text/plain',
    ]), $attachments);

    expect((string) Markdown::html($markdown, $files))->toBe($html)
        ->and(array_map(fn (FeedbackAttachment $file) => Arr::only(AttachmentDocument::of($file), ['id', 'key', 'name', 'url', 'image']), $files))->toEqual($attachments);
})->with(fn () => sharedCases('markdown.json'));

/** The Rust and Go packages read the same file. */
it('writes the shared cases as plain text', function (string $markdown, string $text) {
    expect(PlainText::of($markdown))->toBe($text);
})->with(fn () => sharedCases('plain-text.json'));
