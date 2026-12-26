<?php

use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Actions\TransitionStatus;
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, ReporterAnswer};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Notifications\ReporterReopenedNotification;
use YousefAman\FeedbackBoard\Tests\TestUser;

const ASKED_AT = '2026-10-31T09:00:00+00:00';

function answerResolved(FeedbackItem $item, array $body): TestResponse
{
    return test()->postJson(route('feedback-board.api.v1.reports.answer.store', $item), $body);
}

beforeEach(function () {
    Notification::fake();
    $this->travelTo('2026-10-31 12:00:00');
    [$this->item, $this->reporter] = resolvedReport(now()->subHours(3), ['created_at' => '2026-10-30 12:00:00']);
    $this->dana = TestUser::create(['name' => 'Dana']);
    FeedbackBoard::notifyDevelopersUsing(fn () => [$this->dana]);
    $this->actingAs($this->reporter);
});

it('takes back the time the report\'s document gave', function () {
    $asked = $this->getJson(route('feedback-board.api.v1.reports.show', $this->item))->json('data.asked_at');

    expect($asked)->toBe(ASKED_AT);
    answerResolved($this->item, ['fixed' => true, 'asked_at' => $asked])->assertOk();
});

it('confirms the fix', function () {
    answerResolved($this->item, ['fixed' => true, 'asked_at' => ASKED_AT])
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.confirmed', true)
        ->assertJsonPath('data.asked_at', null)
        ->assertJsonPath('data.status', 'resolved')
        ->assertJsonPath('data.read_before', '2026-10-30T12:00:00+00:00');

    expect($this->item->fresh())->reporter_answer->toBe(ReporterAnswer::Fixed)->status->toBe(FeedbackStatus::Resolved)
        ->reporter_read_at->toDateTimeString()->toBe('2026-10-31 12:00:00');
});

it('opens the report again with what is still wrong', function () {
    answerResolved($this->item, ['fixed' => false, 'asked_at' => ASKED_AT, 'note' => 'Only the first page is right.'])
        ->assertOk()
        ->assertJsonPath('data.status', 'in_review')
        ->assertJsonPath('data.confirmed', false)
        ->assertJsonPath('data.asked_at', null)
        ->assertJsonPath('data.comments.0.body', 'Only the first page is right.')
        ->assertJsonPath('data.comments.0.mine', true);

    expect($this->item->fresh())->reporter_answer->toBe(ReporterAnswer::NotFixed)->status->toBe(FeedbackStatus::InReview);
    Notification::assertSentToTimes($this->dana, ReporterReopenedNotification::class, 1);
});

it('needs no note', function () {
    answerResolved($this->item, ['fixed' => false, 'asked_at' => ASKED_AT])->assertOk()->assertJsonPath('data.comments', []);

    expect($this->item->fresh()->status)->toBe(FeedbackStatus::InReview);
});

it('refuses a late answer, and shows the report as it stands', function (Closure $meanwhile, array $now) {
    $meanwhile($this->item);
    $before = [FeedbackComment::count(), FeedbackActivity::count()];

    $response = answerResolved($this->item, ['fixed' => false, 'asked_at' => ASKED_AT, 'note' => 'Still wrong.'])
        ->assertConflict()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('code', 'late')
        ->assertJsonPath('message', __('feedback-board::feedback-board.answer.late'));

    expect($response->json('data'))->toMatchArray(['id' => $this->item->id, ...$now])
        ->and([FeedbackComment::count(), FeedbackActivity::count()])->toBe($before)
        ->and($this->item->fresh()->reporter_read_at->equalTo(now()))->toBeTrue();
    Notification::assertNotSentTo($this->dana, ReporterReopenedNotification::class);
})->with([
    'opened again by the team' => [
        fn (FeedbackItem $item) => app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::InProgress, null),
        ['status' => 'in_progress', 'asked_at' => null, 'confirmed' => false],
    ],
    'answered in another tab' => [
        fn (FeedbackItem $item) => reporterAnswers($item, ReporterAnswer::Fixed, test()->reporter),
        ['status' => 'resolved', 'asked_at' => null, 'confirmed' => true],
    ],
    'resolved a second time' => [
        fn (FeedbackItem $item) => $item->forceFill(['resolved_at' => '2026-10-31 11:00:00'])->save(),
        ['status' => 'resolved', 'asked_at' => '2026-10-31T11:00:00+00:00', 'confirmed' => false],
    ],
]);

it('refuses an answer to a question that is no longer asked', function () {
    $this->travelTo($this->item->resolved_at->addDays(FeedbackItem::ANSWER_DAYS + 1));

    answerResolved($this->item, ['fixed' => true, 'asked_at' => ASKED_AT])->assertConflict()->assertJsonPath('code', 'late');

    expect($this->item->fresh()->reporter_answer)->toBeNull();
});

it('checks what it is sent', function (array $body, string $field) {
    answerResolved($this->item, [...['fixed' => true, 'asked_at' => ASKED_AT], ...$body])->assertUnprocessable()->assertOnlyJsonValidationErrors([$field]);

    expect($this->item->fresh())->reporter_answer->toBeNull()->reporter_read_at->toBeNull();
})->with([
    'no answer' => [['fixed' => null], 'fixed'],
    'another answer' => [['fixed' => 'maybe'], 'fixed'],
    'no time' => [['asked_at' => null], 'asked_at'],
    'no real time' => [['asked_at' => 'last week-ish'], 'asked_at'],
    'a list as the time' => [['asked_at' => ['2026-10-31']], 'asked_at'],
    'a list as the note' => [['note' => ['a']], 'note'],
    'too long a note' => [['note' => str_repeat('a', 16001)], 'note'],
]);
