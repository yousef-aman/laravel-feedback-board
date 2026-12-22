<?php

use Illuminate\Support\Facades\{Notification, Storage};
use YousefAman\FeedbackBoard\Actions\{ApproveOutcomeReply, EditOutcomeReply, TransitionStatus};
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Models\FeedbackPreparedReply;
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

it('leaves a report as it is when a developer ends it right after the approval', function (FeedbackStatus $to) {
    Notification::fake();
    $reply = prepare($item = openReport(), 'Fixed.');
    $closer = outcomeDeveloper('closer@x.com');
    beforeNextTransaction(fn () => app(TransitionStatus::class)->handle($item->fresh(), $to, $closer));

    approve($reply);

    expect($item->fresh()->status)->toBe($to)
        ->and($item->fresh()->resolved_at === null)->toBe($to !== FeedbackStatus::Resolved)
        ->and($item->activities()->sole()->actor_id)->toBe($closer->id)
        ->and($reply->fresh()->state)->toBe(PreparedReplyState::Discarded);
    Notification::assertCount(1);
})->with([FeedbackStatus::Resolved, FeedbackStatus::Closed, FeedbackStatus::Declined]);

it('approves nothing when a developer ends the report between the check and the approval', function (FeedbackStatus $to) {
    Notification::fake();
    $reply = replyWithImage();
    [$item, $path] = [$reply->item, $reply->image_path];
    beforeReplyWrite(moveInTheGap($item, $closer = outcomeDeveloper('closer@x.com'), $to));

    expect(fn () => approve($reply))->toThrow(fn (OutcomeReplyProblem $e) => expect($e->reason)->toBe('not_open')
        ->and($e->getMessage())->toContain('is '.$to->value));

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Discarded)
        ->and($reply->fresh()->approved_at)->toBeNull()
        ->and(Storage::disk('local')->exists($path))->toBeFalse()
        ->and($item->fresh()->status)->toBe($to)
        ->and($item->activities()->sole()->actor_id)->toBe($closer->id);
    Notification::assertCount(1);
})->with([FeedbackStatus::Resolved, FeedbackStatus::Closed, FeedbackStatus::Declined]);

it('leaves a reply discarded when its report was ended and reopened before the approval', function () {
    $reply = prepare($item = openReport(), 'Fixed.');
    beforeReplyWrite(moveInTheGap($item, outcomeDeveloper('closer@x.com'), FeedbackStatus::Closed, FeedbackStatus::New));

    expect(fn () => approve($reply))->toThrow(fn (OutcomeReplyProblem $e) => expect($e->reason)->toBe('not_active'));

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Discarded)
        ->and($reply->fresh()->approved_at)->toBeNull()
        ->and($item->fresh()->status)->toBe(FeedbackStatus::New);
});

it('leaves a reply discarded when its report was ended while the approval was being undone', function () {
    $reply = approve(prepare($item = openReport(), 'Fixed.'));
    beforeReplyWrite(moveInTheGap($item, outcomeDeveloper('closer@x.com'), FeedbackStatus::Closed));

    $reply->returnToDraft();

    expect($reply->state)->toBe(PreparedReplyState::Discarded)
        ->and($reply->fresh()->state)->toBe(PreparedReplyState::Discarded);
});

it('refuses a reply that changed since its fingerprint was taken, and changes nothing', function () {
    $reply = prepare($item = openReport(), 'Fixed.');
    $seen = $reply->fingerprint();
    app(EditOutcomeReply::class)->handle($reply->fresh(), 'Fixed, edited.', outcomeDeveloper('editor@x.com'));

    expect(fn () => app(ApproveOutcomeReply::class)->handle($reply, outcomeDeveloper(), 'board', $seen))
        ->toThrow(fn (OutcomeReplyProblem $e) => expect($e->reason)->toBe('changed')
            ->and($e->getMessage())->toBe('This reply changed since it was shown. Review it again.'));

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft)
        ->and($reply->fresh()->approved_at)->toBeNull()
        ->and($item->fresh()->status)->toBe(FeedbackStatus::New);
});

it('approves when the fingerprint still matches', function () {
    $reply = prepare(openReport(), 'Fixed.');

    $approved = app(ApproveOutcomeReply::class)->handle($reply, outcomeDeveloper(), 'board', $reply->fresh()->fingerprint());

    expect($approved->fresh()->state)->toBe(PreparedReplyState::Approved);
});

it('refuses to approve a reply with an image from the terminal', function () {
    $reply = replyWithImage();

    expect(fn () => approve($reply, outcomeDeveloper('approver@x.com'), 'terminal'))
        ->toThrow(fn (OutcomeReplyProblem $e) => expect($e->reason)->toBe('has_image'));

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft)
        ->and($reply->fresh()->approved_at)->toBeNull()
        ->and($reply->item->fresh()->status)->toBe(FeedbackStatus::New);

    expect(approve($reply->fresh(), outcomeDeveloper('board@x.com'), 'board')->fresh()->state)->toBe(PreparedReplyState::Approved);
});

it('gives every field the fingerprint covers its own effect on it', function () {
    $reply = approve(prepare(openReport(), 'Fixed.'), outcomeDeveloper('approver@x.com'));
    $base = $reply->fresh()->fingerprint();
    $other = outcomeDeveloper('other@x.com');

    foreach ([
        'state' => PreparedReplyState::Draft,
        'outcome' => FeedbackStatus::Closed,
        'body' => 'Fixed!',
        'image_path' => 'feedback-board/1/a.png',
        'approved_by_type' => 'other',
        'approved_by_id' => $other->id,
    ] as $column => $value) {
        expect($reply->fresh()->forceFill([$column => $value])->fingerprint())->not->toBe($base, $column);
    }

    expect($reply->fresh()->forceFill(['commit_sha' => str_repeat('c', 40)])->fingerprint())->toBe($base)
        ->and(FeedbackPreparedReply::find($reply->id)->fingerprint())->toBe($base)
        ->and(strlen($base))->toBe(64);
});
