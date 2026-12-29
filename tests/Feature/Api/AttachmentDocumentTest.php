<?php

use YousefAman\FeedbackBoard\Api\AttachmentDocument;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

it('describes an attachment without saying where it is stored', function (string $name, ?string $mime, bool $image) {
    $this->travelTo('2026-06-15T12:00:00+00:00');
    $attachment = FeedbackItem::factory()->create()->attachments()->create([
        'disk' => 'local', 'path' => 'feedback-board/1/abc', 'original_name' => $name, 'mime' => $mime, 'size' => 2048,
    ]);

    expect(AttachmentDocument::of($attachment->fresh()))->toBe([
        'id' => $attachment->id,
        'name' => $name,
        'url' => route('feedback-board.attachments.show', $attachment),
        'image' => $image,
        'size' => 2048,
        'key' => null,
        'created_at' => '2026-06-15T12:00:00+00:00',
    ]);
})->with([
    'an image' => ['لقطة.png', 'image/png', true],
    'a document' => ['server.log', 'text/plain', false],
    'a page named like an image' => ['page.png', 'text/html', false],
    'an unknown type' => ['shot.png', null, false],
]);
