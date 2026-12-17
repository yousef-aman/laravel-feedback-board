<?php

use Illuminate\Support\Facades\Storage;
use YousefAman\FeedbackBoard\Mcp\Support\ReportImages;
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackComment, FeedbackItem};

beforeEach(fn () => Storage::fake('local'));

function putImage(FeedbackItem $item, string $name, int $kb = 1, ?FeedbackComment $comment = null, string $disk = 'local', string $mime = 'image/png'): FeedbackAttachment
{
    if ($disk !== 'not-configured') {
        Storage::disk($disk)->put("t/$name", str_repeat('x', 8));
    }

    return FeedbackAttachment::create([
        'feedback_item_id' => $item->id, 'feedback_comment_id' => $comment?->id, 'disk' => $disk,
        'path' => "t/$name", 'original_name' => $name, 'mime' => $mime, 'size' => $kb * 1024,
    ]);
}

it('returns the report\'s images, then the thread\'s', function () {
    $item = FeedbackItem::factory()->create();
    $first = FeedbackComment::factory()->create(['feedback_item_id' => $item->id, 'created_at' => now()->subHour()]);
    $second = FeedbackComment::factory()->create(['feedback_item_id' => $item->id, 'created_at' => now()]);
    $c2 = putImage($item, 'c2.png', comment: $second);
    $c1 = putImage($item, 'c1.png', comment: $first);
    $r = putImage($item, 'r.png');

    $page = ReportImages::page($item, 1, 4, 3072);

    expect(array_column($page['images'], 'attachment_id'))->toBe([$r->id, $c1->id, $c2->id])
        ->and($page['images'][0])->toBe(['attachment_id' => $r->id, 'name' => 'r.png', 'comment_id' => null, 'mime' => 'image/png', 'bytes' => str_repeat('x', 8)])
        ->and($page['images'][1]['comment_id'])->toBe($first->id)
        ->and($page['page'])->toBe(1)
        ->and($page['has_more'])->toBeFalse()
        ->and($page['skipped'])->toBe([]);
});

it('stops a page at max images and continues on the next page', function () {
    $item = FeedbackItem::factory()->create();
    foreach (range(1, 5) as $i) {
        putImage($item, "i$i.png");
    }

    $one = ReportImages::page($item, 1, 4, 3072);
    $two = ReportImages::page($item, 2, 4, 3072);

    expect($one['images'])->toHaveCount(4)->and($one['has_more'])->toBeTrue()
        ->and($two['images'])->toHaveCount(1)->and($two['images'][0]['name'])->toBe('i5.png')->and($two['has_more'])->toBeFalse()
        ->and(ReportImages::page($item, 3, 4, 3072)['images'])->toBe([]);
});

it('skips an image over the size limit and lists it', function () {
    $item = FeedbackItem::factory()->create();
    $big = putImage($item, 'big.png', 4000);
    putImage($item, 'small.png');

    $page = ReportImages::page($item, 1, 1, 3072);

    expect($page['images'])->toHaveCount(1)->and($page['images'][0]['name'])->toBe('small.png')
        ->and($page['skipped'])->toBe([['attachment_id' => $big->id, 'name' => 'big.png', 'reason' => 'too_large']]);
});

it('treats an image larger than one result as too large even under a huge limit', function () {
    $item = FeedbackItem::factory()->create();
    $huge = putImage($item, 'huge.png', 9 * 1024);

    $page = ReportImages::page($item, 1, 4, 20 * 1024);

    expect($page['images'])->toBe([])->and($page['has_more'])->toBeFalse()
        ->and($page['skipped'][0]['attachment_id'])->toBe($huge->id)->and($page['skipped'][0]['reason'])->toBe('too_large');
});

it('keeps one result under 8 MB', function () {
    $item = FeedbackItem::factory()->create();
    foreach (range(1, 3) as $i) {
        putImage($item, "p$i.png", 3000);
    }

    $one = ReportImages::page($item, 1, 4, 3072);
    $two = ReportImages::page($item, 2, 4, 3072);

    expect($one['images'])->toHaveCount(2)->and($one['has_more'])->toBeTrue()
        ->and($two['images'])->toHaveCount(1)->and($two['has_more'])->toBeFalse();
});

it('skips a file gone from its disk and reads one from a disk other than today\'s', function () {
    Storage::fake('old');
    config(['feedback-board.attachments.disk' => 'local']);
    $item = FeedbackItem::factory()->create();
    $old = putImage($item, 'old.png', disk: 'old');
    $gone = putImage($item, 'gone.png');
    Storage::disk('local')->delete($gone->path);
    $unknown = putImage($item, 'nodisk.png', disk: 'not-configured');

    $page = ReportImages::page($item, 1, 4, 3072);

    expect(array_column($page['images'], 'attachment_id'))->toBe([$old->id])
        ->and($page['skipped'])->toBe([
            ['attachment_id' => $gone->id, 'name' => 'gone.png', 'reason' => 'missing'],
            ['attachment_id' => $unknown->id, 'name' => 'nodisk.png', 'reason' => 'missing'],
        ]);
});

it('leaves out files that are not images', function () {
    $item = FeedbackItem::factory()->create();
    putImage($item, 'notes.pdf', mime: 'application/pdf');
    putImage($item, 'logo.svg', mime: 'image/svg+xml');

    $page = ReportImages::page($item, 1, 4, 3072);

    expect($page['images'])->toBe([])->and($page['skipped'])->toBe([])->and($page['has_more'])->toBeFalse();
});

it('reads no file of an earlier page when asked for a later one', function () {
    $item = FeedbackItem::factory()->create();
    $attachments = array_map(fn ($i) => putImage($item, "i$i.png"), range(1, 5));

    $read = [];
    $spy = Mockery::mock(Storage::disk('local'))->makePartial();
    $spy->shouldReceive('get')->andReturnUsing(function ($path) use (&$read) {
        $read[] = $path;

        return 'bytes';
    });
    Storage::set('local', $spy);

    $page = ReportImages::page($item, 2, 2, 3072);

    expect(array_column($page['images'], 'attachment_id'))->toBe([$attachments[2]->id, $attachments[3]->id])
        ->and($read)->toBe(['t/i3.png', 't/i4.png'])
        ->and($page['has_more'])->toBeTrue();
});
