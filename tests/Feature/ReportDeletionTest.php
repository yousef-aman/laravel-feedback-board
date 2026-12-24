<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Schema, Storage};
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Services\{AttachmentStorage, PendingFixImage};

beforeEach(fn () => Storage::fake('local'));

function storedOn(FeedbackItem $item, ?FeedbackComment $comment = null): string
{
    return app(AttachmentStorage::class)->store(UploadedFile::fake()->image('shot.png'), $item, $comment)->path;
}

it("deletes a report's files with it, and only its own", function () {
    [$item, $other] = FeedbackItem::factory()->count(2)->create();
    $paths = [storedOn($item), storedOn($item, FeedbackComment::factory()->for($item, 'item')->create())];
    $kept = storedOn($other);

    $item->delete();

    Storage::disk('local')->assertMissing($paths);
    Storage::disk('local')->assertExists($kept);
});

it('deletes the after image of a waiting reply', function () {
    [$reply] = replyWithUploadLink();
    PendingFixImage::store($reply->fresh(), UploadedFile::fake()->image('after.png'));
    $path = $reply->fresh()->image_path;

    $reply->item->delete();

    Storage::disk('local')->assertMissing($path);
});

it('keeps the files when the delete rolls back', function () {
    $item = FeedbackItem::factory()->create();
    $path = storedOn($item);

    DB::beginTransaction();
    $item->delete();
    DB::rollBack();

    Storage::disk('local')->assertExists($path);
});

it('deletes a report in an app that has not run the prepared-replies migration', function () {
    $item = FeedbackItem::factory()->create();
    $path = storedOn($item);
    Schema::drop('feedback_prepared_replies');

    $item->delete();

    Storage::disk('local')->assertMissing($path);
});
