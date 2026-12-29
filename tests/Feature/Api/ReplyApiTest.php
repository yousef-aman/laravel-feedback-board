<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Exceptions, Notification, Storage};
use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Enums\{AuthorRole, FeedbackStatus};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackAttachment, FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Notifications\{FeedbackRepliedNotification, ReporterRepliedNotification};
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Tests\TestUser;

function replyAsReporter(FeedbackItem $item, array $body): TestResponse
{
    return test()->postJson(route('feedback-board.api.v1.reports.replies.store', $item), $body);
}

/** As a browser sends a form with a file: multipart. */
function replyWithFile(FeedbackItem $item, array $fields, UploadedFile $file): TestResponse
{
    return test()->post(route('feedback-board.api.v1.reports.replies.store', $item), [...$fields, 'file' => $file], ['Accept' => 'application/json']);
}

beforeEach(function () {
    Storage::fake('local');
    Notification::fake();
    $this->travelTo('2026-10-31 12:00:00');
    $this->dana = TestUser::create(['name' => 'Dana']);
    FeedbackBoard::resolveDevelopersUsing(fn ($user) => $user->name === 'Dana');
    FeedbackBoard::notifyDevelopersUsing(fn () => [$this->dana]);
    $this->lena = TestUser::create(['name' => 'Lena']);
    $this->item = FeedbackItem::factory()->for($this->lena, 'reporter')->create(['created_at' => '2026-10-30 12:00:00', 'reporter_activity_at' => '2026-10-30 12:00:00']);
    $this->actingAs($this->lena);
});

it('posts the reporter\'s words, tells the developers, and answers with the report', function () {
    $response = replyAsReporter($this->item, ['body' => 'It happens in Safari too.'])
        ->assertCreated()
        ->assertHeader('Cache-Control', 'no-store, private');

    $comment = FeedbackComment::sole();
    expect($comment)->body->toBe('It happens in Safari too.')->is_internal->toBeFalse()->author_role->toBe(AuthorRole::Reporter)
        ->and($comment->author->is($this->lena))->toBeTrue()
        ->and($response->json('data.comment_id'))->toBe($comment->id)
        ->and($response->json('data.report'))->toMatchArray(['id' => $this->item->id, 'status' => 'new'])
        ->and($response->json('data.report.comments'))->toBe([[
            'id' => $comment->id,
            'role' => 'reporter',
            'mine' => true,
            'body' => 'It happens in Safari too.',
            'format' => 'plain',
            'edited_at' => null,
            'editable' => true,
            'created_at' => '2026-10-31T12:00:00+00:00',
            'attachments' => [],
        ]])
        ->and($this->item->fresh()->reporter_activity_at->toDateTimeString())->toBe('2026-10-31 12:00:00');
    Notification::assertSentToTimes($this->dana, ReporterRepliedNotification::class, 1);
    Notification::assertNotSentTo($this->lena, FeedbackRepliedNotification::class);
});

it('is always public and the reporter\'s own, whatever else is sent', function () {
    replyAsReporter($this->item, ['body' => 'Hello', 'is_internal' => true, 'internal' => true, 'author_role' => 'developer', 'status' => 'closed'])->assertCreated();

    expect(FeedbackComment::sole())->is_internal->toBeFalse()->author_role->toBe(AuthorRole::Reporter)
        ->and($this->item->fresh()->status)->toBe(FeedbackStatus::New);
});

it('reads the report: replies that arrived meanwhile are not unread', function () {
    FeedbackComment::factory()->for($this->item, 'item')->create(['author_role' => 'developer', 'created_at' => now()->subMinute()]);

    replyAsReporter($this->item, ['body' => 'Thank you.'])->assertJsonPath('data.report.read_before', '2026-10-30T12:00:00+00:00');

    expect($this->getJson(route('feedback-board.api.v1.reports.index'))->json('data.0.unread'))->toBe(0);
});

it('stores the image with its reply', function (array $fields, string $body) {
    $response = replyWithFile($this->item, $fields, UploadedFile::fake()->image('after.png'))->assertCreated();

    $file = FeedbackAttachment::sole();
    expect(FeedbackComment::sole())->body->toBe($body)->id->toBe($file->feedback_comment_id)
        ->and($response->json('data.report.comments.0.attachments.0'))->toMatchArray(['id' => $file->id, 'name' => 'after.png', 'image' => true])
        ->and($response->json('data.report.attachments'))->toBe([]);
    Storage::disk('local')->assertExists($file->path);
    Notification::assertCount(1);
})->with([
    'with text' => [['body' => 'Like this.'], 'Like this.'],
    'on its own' => [[], ''],
    'on its own, with an empty text' => [['body' => ''], ''],
]);

it('needs a text or an image', function (array $body) {
    replyAsReporter($this->item, $body)->assertUnprocessable()->assertExactJson([
        'message' => __('feedback-board::feedback-board.composer.empty'),
        'errors' => ['body' => [__('feedback-board::feedback-board.composer.empty')]],
    ]);

    expect(FeedbackComment::count())->toBe(0);
})->with(['neither' => [[]], 'an empty text' => [['body' => '']], 'only spaces' => [['body' => " \n "]], 'null' => [['body' => null, 'file' => null]]]);

it('refuses a text that is none, or longer than a report may be', function (mixed $body) {
    replyAsReporter($this->item, ['body' => $body])->assertUnprocessable()->assertOnlyJsonValidationErrors(['body']);

    expect(FeedbackComment::count())->toBe(0);
})->with(['a list' => [['a']], 'too long' => [str_repeat('a', 16001)]]);

it('takes 16000 four-byte characters', function () {
    replyAsReporter($this->item, ['body' => str_repeat('😀', 16000)])->assertCreated();
});

it('takes images only, up to the configured size', function (Closure $file) {
    config()->set('feedback-board.attachments.max_kb', 100);

    replyWithFile($this->item, ['body' => 'See the file.'], $file())->assertUnprocessable()->assertOnlyJsonValidationErrors(['file']);

    expect(FeedbackComment::count())->toBe(0)->and(FeedbackAttachment::count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'a pdf' => [fn () => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')],
    'an svg' => [fn () => UploadedFile::fake()->createWithContent('a.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')],
    'too large' => [fn () => UploadedFile::fake()->image('a.png')->size(101)],
]);

it('leaves no reply behind when its image cannot be stored', function () {
    Exceptions::fake();
    $this->mock(AttachmentStorage::class, function ($mock) {
        $mock->makePartial();
        $mock->shouldReceive('put')->andThrow(new RuntimeException('Attachment storage failed.'));
    });

    replyWithFile($this->item, ['body' => 'Like this.'], UploadedFile::fake()->image('after.png'))->assertServerError();

    expect(FeedbackComment::count())->toBe(0)->and(FeedbackActivity::count())->toBe(0)
        ->and($this->item->fresh()->reporter_activity_at->toDateTimeString())->toBe('2026-10-30 12:00:00');
    Notification::assertNothingSent();
});

it('limits replies and answers together, per user', function () {
    $answer = fn (FeedbackItem $item) => $this->postJson(route('feedback-board.api.v1.reports.answer.store', $item), []);

    foreach (range(1, 10) as $count) {
        replyAsReporter($this->item, ['body' => "Reply {$count}"])->assertCreated();
        $answer($this->item)->assertUnprocessable();
    }

    replyAsReporter($this->item, ['body' => 'One more'])->assertTooManyRequests();
    $answer($this->item)->assertTooManyRequests();
    expect(FeedbackComment::count())->toBe(10);

    $this->actingAs($this->dana);
    replyAsReporter(FeedbackItem::factory()->for($this->dana, 'reporter')->create(), ['body' => 'Mine'])->assertCreated();
});
