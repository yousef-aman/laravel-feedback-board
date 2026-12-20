<?php

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\{Cache, Event};
use YousefAman\FeedbackBoard\Actions\PrepareOutcomeReply;
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Events\{FeedbackReplied, FeedbackStatusChanged};
use YousefAman\FeedbackBoard\Support\OutcomeReplyProblem;

beforeEach(fn () => onCeiling('drafts'));

it('prepares a draft that changes nothing a reporter or a destination can see', function () {
    Event::fake([FeedbackStatusChanged::class, FeedbackReplied::class]);
    $item = openReport();
    $before = $item->reporter_activity_at;

    $reply = app(PrepareOutcomeReply::class)->handle($item, FeedbackStatus::Resolved, 'Fixed.', $key = draftsKey());

    expect($reply->state)->toBe(PreparedReplyState::Draft)
        ->and($reply->agent_key_name)->toBe($key->name)
        ->and($reply->preparedBy->is($key->owner))->toBeTrue()
        ->and($item->fresh()->status)->toBe(FeedbackStatus::New)
        ->and($item->fresh()->reporter_activity_at)->toEqual($before)
        ->and($item->comments()->count())->toBe(0);
    Event::assertNotDispatched(FeedbackStatusChanged::class);
    Event::assertNotDispatched(FeedbackReplied::class);
});

it('keeps one active reply per report', function () {
    $first = prepare($item = openReport(), 'One.');
    $second = prepare($item, 'Two.');
    expect($first->fresh()->state)->toBe(PreparedReplyState::Discarded)
        ->and($item->preparedReply->is($second))->toBeTrue()
        ->and($item->preparedReplies()->active()->count())->toBe(1);
});

it('keeps an approved reply unless told to replace it', function () {
    $approved = approve(prepare($item = openReport(), 'One.'));
    expect(fn () => prepare($item, 'Two.'))->toThrow(OutcomeReplyProblem::class)
        ->and($approved->fresh()->state)->toBe(PreparedReplyState::Approved);
    $new = prepare($item, 'Two.', replaceApproved: true);
    expect($approved->fresh()->state)->toBe(PreparedReplyState::Discarded)->and($new->state)->toBe(PreparedReplyState::Draft);
});

it('refuses a report that is not open', function (FeedbackStatus $status) {
    expect(fn () => prepare(reportWith($status), 'x'))->toThrow(fn (OutcomeReplyProblem $e) => $e->reason === 'not_open');
})->with([FeedbackStatus::Resolved, FeedbackStatus::Closed, FeedbackStatus::Declined]);

it('answers busy while another write holds the report', function () {
    $item = openReport();
    $lock = Cache::store(config('feedback-board.destinations.lock_store'))->lock('feedback-board:prepared:'.$item->id, 10);
    $lock->get();
    expect(fn () => prepare($item, 'x'))->toThrow(LockTimeoutException::class);
    $lock->release();
    expect($item->preparedReplies()->count())->toBe(0);
});
