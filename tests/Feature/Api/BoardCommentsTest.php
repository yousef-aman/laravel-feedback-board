<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Exceptions, Notification, Storage};
use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Enums\AuthorRole;
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackAttachment, FeedbackComment, FeedbackItem, FeedbackRead};
use YousefAman\FeedbackBoard\Notifications\FeedbackRepliedNotification;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Tests\TestUser;

function commentOnBoard(FeedbackItem $item, array $body, array $headers = []): TestResponse
{
    return test()->postJson(route('feedback-board.api.v1.board.reports.comments.store', $item), $body, $headers);
}

/** As a browser sends a form with a file: multipart, every other field a string. */
function commentWithFile(FeedbackItem $item, array $fields, UploadedFile $file): TestResponse
{
    return test()->post(route('feedback-board.api.v1.board.reports.comments.store', $item), [...$fields, 'file' => $file], ['Accept' => 'application/json']);
}

beforeEach(function () {
    Storage::fake('local');
    Notification::fake();
    config()->set('feedback-board.authorization.developer_resolver', fn ($user) => $user->email !== 'reporter@x.com');
    $this->item = openReport();
    $this->reporter = $this->item->reporter;
    $this->dev = TestUser::create(['name' => 'Dana', 'email' => 'dana@x.com']);
    $this->actingAs($this->dev);
});

it('posts a reply the reporter is told about, and answers with the report', function () {
    $response = commentOnBoard($this->item, ['body' => 'Which browser?', 'internal' => false])
        ->assertCreated()
        ->assertHeader('Cache-Control', 'no-store, private');

    $comment = FeedbackComment::sole();
    expect($comment)->body->toBe('Which browser?')->is_internal->toBeFalse()->author_role->toBe(AuthorRole::Developer)
        ->and($comment->author->is($this->dev))->toBeTrue()
        ->and($response->json('data.comment_id'))->toBe($comment->id)
        ->and($response->json('data.report.id'))->toBe($this->item->id)
        ->and($response->json('data.report.feed.0'))->toMatchArray(['kind' => 'comment', 'id' => $comment->id, 'name' => 'Dana', 'internal' => false, 'body' => 'Which browser?'])
        ->and(FeedbackRead::sole())->feedback_item_id->toBe($this->item->id)->reader_id->toBe($this->dev->id);
    Notification::assertSentTo($this->reporter, FeedbackRepliedNotification::class, fn ($notification) => $notification->comment->is($comment));
});

it('keeps an internal note between developers', function () {
    commentOnBoard($this->item, ['body' => 'Same as last week.', 'internal' => true])
        ->assertCreated()
        ->assertJsonPath('data.report.feed.0.internal', true);

    expect(FeedbackComment::sole()->is_internal)->toBeTrue();
    Notification::assertNothingSent();
});

it('stores the image with its comment', function (array $fields, bool $internal, string $body) {
    $response = commentWithFile($this->item, $fields, UploadedFile::fake()->image('after.png'))->assertCreated();

    $comment = FeedbackComment::sole();
    $file = FeedbackAttachment::sole();
    expect($comment)->body->toBe($body)->is_internal->toBe($internal)
        ->and($file->feedback_comment_id)->toBe($comment->id)
        ->and($response->json('data.report.feed.0.attachments.0'))->toMatchArray(['id' => $file->id, 'name' => 'after.png', 'image' => true])
        ->and($response->json('data.report.attachments.0.id'))->toBe($file->id)
        ->and($response->json('data.report.cover'))->toBeNull();
    Storage::disk('local')->assertExists($file->path);
    Notification::assertCount($internal ? 0 : 1);
})->with([
    'with text' => [['body' => 'Like this?', 'internal' => '0'], false, 'Like this?'],
    'on its own' => [['internal' => '0'], false, ''],
    'on its own, with an empty text' => [['body' => '', 'internal' => '0'], false, ''],
    'in a note' => [['body' => 'Before the fix.', 'internal' => '1'], true, 'Before the fix.'],
]);

it('needs a text or an image', function (array $body) {
    commentOnBoard($this->item, $body + ['internal' => false])
        ->assertUnprocessable()
        ->assertExactJson([
            'message' => __('feedback-board::feedback-board.composer.empty'),
            'errors' => ['body' => [__('feedback-board::feedback-board.composer.empty')]],
        ]);

    expect(FeedbackComment::count())->toBe(0)->and(FeedbackRead::count())->toBe(0);
})->with(['neither' => [[]], 'an empty text' => [['body' => '']], 'only spaces' => [['body' => " \n "]], 'null' => [['body' => null, 'file' => null]]]);

it('refuses a text that is none, or longer than a report may be', function (mixed $body) {
    commentOnBoard($this->item, ['body' => $body, 'internal' => false])->assertUnprocessable()->assertOnlyJsonValidationErrors(['body']);

    expect(FeedbackComment::count())->toBe(0);
})->with(['a list' => [['a']], 'too long' => [str_repeat('a', 16001)]]);

it('takes 16000 four-byte characters', function () {
    commentOnBoard($this->item, ['body' => str_repeat('😀', 16000), 'internal' => false])->assertCreated();
});

it('does not guess whether the reporter may read it', function (array $body) {
    commentOnBoard($this->item, ['body' => 'Not for them.'] + $body)->assertUnprocessable()->assertOnlyJsonValidationErrors(['internal']);

    expect(FeedbackComment::count())->toBe(0);
})->with(['left out' => [[]], 'null' => [['internal' => null]], 'something else' => [['internal' => 'maybe']]]);

it('takes images only, up to the configured size', function (Closure $file) {
    config()->set('feedback-board.attachments.max_kb', 100);

    commentWithFile($this->item, ['body' => 'See the file.', 'internal' => '0'], $file())->assertUnprocessable()->assertOnlyJsonValidationErrors(['file']);

    expect(FeedbackComment::count())->toBe(0)->and(FeedbackAttachment::count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'a pdf' => [fn () => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')],
    'an svg' => [fn () => UploadedFile::fake()->createWithContent('a.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')],
    'too large' => [fn () => UploadedFile::fake()->image('a.png')->size(101)],
]);

it('says first that the image did not arrive', function () {
    $lost = new UploadedFile('', 'after.png', null, UPLOAD_ERR_INI_SIZE, true);

    $errors = commentWithFile($this->item, ['internal' => '0'], $lost)->assertUnprocessable()->json('errors');

    expect(array_key_first($errors))->toBe('file')->and(FeedbackComment::count())->toBe(0);
});

it('leaves no comment behind when its image cannot be stored', function () {
    Exceptions::fake();
    $this->mock(AttachmentStorage::class, function ($mock) {
        $mock->makePartial();
        $mock->shouldReceive('put')->andThrow(new RuntimeException('Attachment storage failed.'));
    });

    commentWithFile($this->item, ['body' => 'Like this?', 'internal' => '0'], UploadedFile::fake()->image('after.png'))->assertServerError();

    expect(FeedbackComment::count())->toBe(0)->and(FeedbackActivity::count())->toBe(0);
    Notification::assertNothingSent();
});

it('posts once for a repeated request', function () {
    $key = ['Idempotency-Key' => 'a1b2'];

    $first = commentOnBoard($this->item, ['body' => 'Fixed in 2.1.', 'internal' => false], $key)->assertCreated()->json('data.comment_id');
    commentOnBoard($this->item, ['body' => 'Fixed in 2.1.', 'internal' => false], $key)->assertCreated()
        ->assertJsonPath('data.comment_id', $first)
        ->assertJsonPath('data.report.feed.0.id', $first);

    expect(FeedbackComment::count())->toBe(1);
    Notification::assertCount(1);

    // The key belongs to one report.
    $other = FeedbackItem::factory()->create();
    commentOnBoard($other, ['body' => 'Fixed in 2.1.', 'internal' => false], $key)->assertCreated();
    expect($other->comments()->count())->toBe(1);
});
