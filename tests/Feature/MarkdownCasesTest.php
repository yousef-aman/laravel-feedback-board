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

it('writes a plain text as Markdown that reads the same', function (string $text) {
    $markdown = PlainText::toMarkdown($text);

    expect(PlainText::of($markdown))->toBe($text)
        ->and((string) Markdown::html($markdown, []))->not->toMatch('/<(?!\/?(p|br|a)\b)/');
})->with([
    'words' => ['It fails.'],
    'signs' => ['2 * 3 * 4, _name_, `code`, ~~gone~~ [x](y) ![z](image:abcd12345) \\ a|b'],
    'markup' => ['<b>5</b> &amp; <script>'],
    'a heading, rules and quotes' => ["# One\n---\n===\n> quote"],
    'lists' => ["- one\n+ two\n1. three\n2) four"],
    'addresses' => ['See https://example.com/a_b_c?d=*e* and www.example.com/_x_'],
    'arabic' => ["لا يعمل\n1. زر *الحفظ*"],
]);

/** A version of the library before 2.12 cuts the first ones in the middle of a letter, and half a letter fails in JSON and in the database. */
it('ends an address where the sentence goes on, whatever the version of the library', function (string $markdown, string $url, string $after) {
    $html = (string) Markdown::html($markdown);

    expect(json_encode($html))->not->toBeFalse()
        ->and($html)->toContain('href="'.$url.'">'.$url.'</a>'.$after.'</p>')
        ->and(PlainText::of($markdown))->toBe($markdown);
})->with([
    'two bytes' => ['(https://example.com/a)é)', 'https://example.com/a)é', ')'],
    'arabic' => ['(see https://example.com/a)ثم)', 'https://example.com/a)ثم', ')'],
    'three bytes' => ['(https://example.com/a)猫)', 'https://example.com/a)猫', ')'],
    'four bytes' => ['(https://example.com/a)𠀀)', 'https://example.com/a)𠀀', ')'],
    'a query' => ['(https://example.com/?q[]=a)é)', 'https://example.com/?q[]=a)é', ')'],
    'the same address twice' => ['(https://example.com/a)é) (https://example.com/a)è)', 'https://example.com/a)è', ')'],
    'more brackets' => ['(https://example.com/a))é)', 'https://example.com/a))é', ')'],
    'whole letters' => ['(https://example.com/é)', 'https://example.com/é', ')'],
    'marks before the bracket' => ['(https://example.com/a.")', 'https://example.com/a', '.&quot;)'],
    'a sign that no address has' => ['(https://example.com/a)b|)', 'https://example.com/a)b', '|)'],
]);
