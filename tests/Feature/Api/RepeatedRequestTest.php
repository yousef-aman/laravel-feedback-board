<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Event, Exceptions, Notification, Storage};
use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Events\{FeedbackItemCreated, FeedbackReplied};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Notifications\{NewFeedbackNotification, ReporterRepliedNotification};
use YousefAman\FeedbackBoard\Tests\TestUser;

function reportOnce(?string $key, array $body = []): TestResponse
{
    return test()->postJson(route('feedback-board.api.v1.reports.store'), ['type' => 'bug', 'title' => 'Save fails', ...$body], $key === null ? [] : ['Idempotency-Key' => $key])->assertCreated();
}

function replyOnce(FeedbackItem $item, string $key, ?UploadedFile $file = null): TestResponse
{
    return test()->post(route('feedback-board.api.v1.reports.replies.store', $item), ['body' => 'Any news?', 'file' => $file], ['Idempotency-Key' => $key])->assertCreated();
}

beforeEach(function () {
    Storage::fake('local');
    Notification::fake();
    $this->dana = TestUser::create(['name' => 'Dana']);
    $this->lena = TestUser::create(['name' => 'Lena']);
    $this->yara = TestUser::create(['name' => 'Yara']);
    FeedbackBoard::notifyDevelopersUsing(fn () => [$this->dana]);
    $this->actingAs($this->lena);
});

it('makes one report and one mail of a report sent twice', function () {
    $first = reportOnce('a1b2')->json();

    reportOnce('a1b2')->assertExactJson($first);

    expect(FeedbackItem::count())->toBe(1);
    Notification::assertSentToTimes($this->dana, NewFeedbackNotification::class, 1);
});

it('gives the same key of another user a report of their own', function () {
    $first = reportOnce('a1b2')->json('data.id');
    $this->actingAs($this->yara);

    expect(reportOnce('a1b2')->json('data.id'))->not->toBe($first)
        ->and(FeedbackItem::ownedBy($this->yara)->count())->toBe(1)
        ->and(FeedbackItem::ownedBy($this->lena)->count())->toBe(1);
});

it('makes a report of every request without a key, or with another', function () {
    reportOnce(null);
    reportOnce(null);
    reportOnce('a1b2');
    reportOnce('c3d4');

    expect(FeedbackItem::count())->toBe(4);
});

it('forgets a key after an hour', function () {
    reportOnce('a1b2');
    $this->travel(61)->minutes();
    reportOnce('a1b2');

    expect(FeedbackItem::count())->toBe(2);
});

it('checks a repeated request again', function () {
    reportOnce('a1b2');
    FeedbackBoard::resolveReportersUsing(fn () => false);

    $this->postJson(route('feedback-board.api.v1.reports.store'), ['type' => 'bug', 'title' => 'Save fails'], ['Idempotency-Key' => 'a1b2'])->assertForbidden();
});

it('makes one reply, one image and one mail of a reply sent twice', function () {
    $item = FeedbackItem::factory()->for($this->lena, 'reporter')->create();

    $first = replyOnce($item, 'a1b2', UploadedFile::fake()->image('after.png'))->json('data.comment_id');
    replyOnce($item, 'a1b2', UploadedFile::fake()->image('after.png'))
        ->assertJsonPath('data.comment_id', $first)
        ->assertJsonCount(1, 'data.report.comments');

    expect(FeedbackComment::count())->toBe(1)->and(FeedbackAttachment::count())->toBe(1);
    Notification::assertSentToTimes($this->dana, ReporterRepliedNotification::class, 1);
});

it('keeps a key to one report and one kind of request', function () {
    [$one, $two] = FeedbackItem::factory()->count(2)->for($this->lena, 'reporter')->create();

    replyOnce($one, 'a1b2');
    replyOnce($two, 'a1b2');
    reportOnce('a1b2');

    expect([$one->comments()->count(), $two->comments()->count(), FeedbackItem::count()])->toBe([1, 1, 3]);
});

it('does not do the work again when only something after it failed', function () {
    Exceptions::fake();
    $item = FeedbackItem::factory()->for($this->lena, 'reporter')->create();
    $send = [
        fn () => $this->postJson(route('feedback-board.api.v1.reports.store'), ['type' => 'bug', 'title' => 'Save fails'], ['Idempotency-Key' => 'a1b2']),
        fn () => $this->post(route('feedback-board.api.v1.reports.replies.store', $item), ['body' => 'Any news?', 'file' => UploadedFile::fake()->image('after.png')], ['Idempotency-Key' => 'a1b2']),
    ];
    // The app's own listener, as one that tells a CRM.
    $down = true;
    Event::listen([FeedbackItemCreated::class, FeedbackReplied::class], function () use (&$down) {
        DB::afterCommit(fn () => throw_if($down, RuntimeException::class, 'The CRM is down.'));
    });
    foreach ($send as $request) {
        $request()->assertServerError();
    }

    $down = false;
    foreach ($send as $request) {
        $request()->assertCreated();
    }

    expect([FeedbackItem::count(), FeedbackComment::count(), FeedbackAttachment::count()])->toBe([2, 1, 1]);
    Storage::disk('local')->assertExists(FeedbackAttachment::sole()->path);
    expect(Storage::disk('local')->allFiles())->toHaveCount(1);
});
