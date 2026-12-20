<?php

use Illuminate\Support\Facades\Notification;
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Support\OutcomeReplyProblem;

beforeEach(fn () => onCeiling('drafts'));

it('moves a new or in-review report to in progress when a resolved reply is approved', function (FeedbackStatus $from) {
    Notification::fake();
    $item = openReport($from);
    $approver = outcomeDeveloper('approver@x.com');

    $reply = approve(prepare($item, 'Fixed.'), $approver, 'terminal');

    expect($item->fresh()->status)->toBe(FeedbackStatus::InProgress)
        ->and($item->activities()->first()->actor_id)->toBe($approver->id)
        ->and($reply->state)->toBe(PreparedReplyState::Approved)
        ->and($reply->approved_via)->toBe('terminal')
        ->and($reply->approved_at)->not->toBeNull()
        ->and($reply->approvedBy->is($approver))->toBeTrue();
    Notification::assertNothingSent();
})->with([FeedbackStatus::New, FeedbackStatus::InReview]);

it('moves nothing when the report is already in progress', function () {
    $item = openReport(FeedbackStatus::InProgress);
    approve(prepare($item, 'Fixed.'));
    expect($item->fresh()->status)->toBe(FeedbackStatus::InProgress)->and($item->activities()->count())->toBe(0);
});

it('moves nothing for declined and closed outcomes', function (FeedbackStatus $outcome) {
    $item = openReport();
    $reply = approve(prepare($item, 'No.', outcome: $outcome));
    expect($item->fresh()->status)->toBe(FeedbackStatus::New)->and($reply->state)->toBe(PreparedReplyState::Approved);
})->with([FeedbackStatus::Declined, FeedbackStatus::Closed]);

it('refuses a reply that is not active', function (PreparedReplyState $state) {
    $reply = prepare(openReport(), 'x');
    $reply->update(['state' => $state]);
    expect(fn () => approve($reply))->toThrow(fn (OutcomeReplyProblem $e) => $e->reason === 'not_active');
})->with([PreparedReplyState::Sent, PreparedReplyState::Discarded]);

it('discards the reply when its report was closed while the ceiling was off', function () {
    $item = openReport();
    $reply = prepare($item, 'x');
    $item->forceFill(['status' => FeedbackStatus::Closed])->save();

    expect(fn () => approve($reply))->toThrow(fn (OutcomeReplyProblem $e) => $e->reason === 'not_open')
        ->and($reply->fresh()->state)->toBe(PreparedReplyState::Discarded);
});
