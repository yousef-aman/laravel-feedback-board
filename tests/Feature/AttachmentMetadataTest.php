<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use YousefAman\FeedbackBoard\Livewire\FeedbackForm;
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackItem};
use YousefAman\FeedbackBoard\Services\{AttachmentStorage, PendingFixImage};
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(fn () => Storage::fake('local'));

function photoWithLocation(): UploadedFile
{
    $jpeg = UploadedFile::fake()->image('photo.jpg', 20, 20)->getContent();
    $payload = "Exif\0\0GPS 24.7136N 46.6753E";

    return UploadedFile::fake()->createWithContent('photo.jpg', "\xFF\xD8\xFF\xE1".pack('n', strlen($payload) + 2).$payload.substr($jpeg, 2));
}

it('stores a photo without its location', function () {
    $attachment = app(AttachmentStorage::class)->store(photoWithLocation(), FeedbackItem::factory()->create());
    $stored = Storage::disk('local')->get($attachment->path);

    expect($stored)->not->toContain('GPS')
        ->and($attachment->size)->toBe(strlen($stored))
        ->and($attachment->mime)->toBe('image/jpeg')
        ->and($attachment->original_name)->toBe('photo.jpg')
        ->and($attachment->path)->toEndWith('.jpg');
});

it('stores a photo sent from the report form without its location', function () {
    $user = TestUser::create(['name' => 'Client', 'email' => 'c@x.com']);

    Livewire::actingAs($user)->test(FeedbackForm::class)
        ->set('title', 'Broken')->set('description', 'It broke')
        ->set('upload', photoWithLocation())
        ->call('submit')->assertHasNoErrors();

    expect(Storage::disk('local')->get(FeedbackAttachment::sole()->path))->not->toContain('GPS');
});

it('stores an after image without its location', function () {
    [$reply] = replyWithUploadLink();

    PendingFixImage::store($reply->fresh(), photoWithLocation());

    expect(Storage::disk('local')->get($reply->fresh()->image_path))->not->toContain('GPS')
        ->and($reply->fresh()->image_size)->toBe(strlen(Storage::disk('local')->get($reply->fresh()->image_path)));
});

it('keeps the original when the app turns the cleaning off', function () {
    config()->set('feedback-board.attachments.strip_metadata', false);

    $attachment = app(AttachmentStorage::class)->store(photoWithLocation(), FeedbackItem::factory()->create());

    expect(Storage::disk('local')->get($attachment->path))->toContain('GPS');
});

it('cleans photos in an app whose published config has no such key', function () {
    config()->set('feedback-board.attachments', Arr::except(config('feedback-board.attachments'), 'strip_metadata'));

    $attachment = app(AttachmentStorage::class)->store(photoWithLocation(), FeedbackItem::factory()->create());

    expect(Storage::disk('local')->get($attachment->path))->not->toContain('GPS');
});

it('stores other files as they were sent', function () {
    $file = UploadedFile::fake()->createWithContent('app.log', 'GPS module failed');

    $attachment = app(AttachmentStorage::class)->store($file, FeedbackItem::factory()->create());

    expect(Storage::disk('local')->get($attachment->path))->toBe('GPS module failed');
});
