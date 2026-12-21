<?php

use Illuminate\Support\Facades\{Exceptions, Schema};
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use YousefAman\FeedbackBoard\Actions\{DiscardOutcomeReply, EditOutcomeReply, TransitionStatus};
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Livewire\AgentKeys;
use YousefAman\FeedbackBoard\Models\FeedbackPreparedReply;
use YousefAman\FeedbackBoard\Support\OutcomeReplyProblem;

beforeEach(fn () => onCeiling('drafts'));

it('keeps a draft a draft when edited', function () {
    $reply = app(EditOutcomeReply::class)->handle(prepare(openReport(), 'One.'), 'Two.', outcomeDeveloper());
    expect($reply->state)->toBe(PreparedReplyState::Draft)->and($reply->fresh()->body)->toBe('Two.');
});

it('keeps an approved reply approved when edited, with the editor as approver', function () {
    $editor = outcomeDeveloper('editor@x.com');
    $reply = approve(prepare(openReport(), 'One.'), outcomeDeveloper('first@x.com'), 'terminal');

    $reply = app(EditOutcomeReply::class)->handle($reply, 'Two.', $editor);

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Approved)
        ->and($reply->approved_via)->toBe('board')
        ->and($reply->approvedBy->is($editor))->toBeTrue();
});

it('refuses a body that is empty or over the limit, and accepts a link', function () {
    config()->set('feedback-board.mcp.reply_max_chars', 10);
    $reply = prepare(openReport(), 'One.');
    $edit = fn (string $body) => app(EditOutcomeReply::class)->handle($reply, $body, outcomeDeveloper());

    expect(fn () => $edit(str_repeat('é', 11)))->toThrow(ValidationException::class)
        ->and(fn () => $edit('   '))->toThrow(ValidationException::class)
        ->and($edit('a.io/x?y=1'))->toBeInstanceOf(FeedbackPreparedReply::class)
        ->and($edit(str_repeat('é', 10))->body)->toBe(str_repeat('é', 10));
});

it('discards a reply', function () {
    $reply = prepare(openReport(), 'x');
    app(DiscardOutcomeReply::class)->handle($reply);
    expect($reply->fresh()->state)->toBe(PreparedReplyState::Discarded);
});

it('returns only the terminal approvals of one key to draft', function () {
    $key = draftsKey();
    $terminal = approve(prepare(openReport(), 'a', $key), null, 'terminal');
    $board = approve(prepare(openReport(), 'b', $key), null, 'board');
    $other = approve(prepare(openReport(), 'c', draftsKey(name: 'other')), null, 'terminal');

    expect(FeedbackPreparedReply::returnKeyApprovalsToDraft($key->id))->toBe(1)
        ->and($terminal->fresh()->state)->toBe(PreparedReplyState::Draft)
        ->and($terminal->fresh()->approved_via)->toBeNull()
        ->and($terminal->fresh()->approved_at)->toBeNull()
        ->and($terminal->fresh()->approved_by_id)->toBeNull()
        ->and($board->fresh()->state)->toBe(PreparedReplyState::Approved)
        ->and($other->fresh()->state)->toBe(PreparedReplyState::Approved);
});

it('returns the terminal approvals of a key to draft when the key is revoked', function () {
    $owner = outcomeDeveloper();
    $key = draftsKey($owner);
    $reply = approve(prepare(openReport(), 'a', $key), null, 'terminal');

    Livewire::actingAs($owner)->test(AgentKeys::class)->call('revoke', $key->id);

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft);
});

it('discards the active reply when a developer moves the report to a terminal status', function (FeedbackStatus $to) {
    $item = openReport();
    $reply = prepare($item, 'x');

    app(TransitionStatus::class)->handle($item, $to, outcomeDeveloper());

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Discarded);
})->with([FeedbackStatus::Resolved, FeedbackStatus::Closed, FeedbackStatus::Declined]);

it('leaves the reply alone on a move to an open status', function () {
    $item = openReport();
    $reply = prepare($item, 'x');
    app(TransitionStatus::class)->handle($item, FeedbackStatus::InReview, outcomeDeveloper());
    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft);
});

it('runs no query on the table while the ceiling is off', function () {
    onCeiling('off');
    Schema::drop('feedback_prepared_replies');
    $item = openReport();

    app(TransitionStatus::class)->handle($item, FeedbackStatus::Resolved, outcomeDeveloper());

    expect($item->fresh()->status)->toBe(FeedbackStatus::Resolved);
});

it('ends a terminal approval of a key revoked while the ceiling was off', function () {
    $owner = outcomeDeveloper();
    $key = draftsKey($owner);
    $reply = approve(prepare(openReport(), 'a', $key), null, 'terminal');

    onCeiling('off');
    Livewire::actingAs($owner)->test(AgentKeys::class)->call('revoke', $key->id);
    onCeiling('drafts');

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft);
});

it('does not resurrect a discarded reply when returning it to draft', function () {
    $reply = approve(prepare(openReport(), 'a'), null, 'terminal');
    app(DiscardOutcomeReply::class)->handle($reply);

    $reply->returnToDraft();

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Discarded);
});

it('leaves an approval alone that moved to the board before the key approvals were returned', function () {
    $key = draftsKey();
    $reply = approve(prepare(openReport(), 'a', $key), null, 'terminal');
    FeedbackPreparedReply::whereKey($reply->id)->update(['approved_via' => 'board']);

    expect(FeedbackPreparedReply::returnKeyApprovalsToDraft($key->id))->toBe(0)
        ->and($reply->fresh()->state)->toBe(PreparedReplyState::Approved);
});

it('refuses to discard or edit a reply that changed since its fingerprint was taken', function (Closure $act) {
    $reply = prepare(openReport(), 'Fixed.');
    $seen = $reply->fingerprint();
    $reply->forceFill(['body' => 'Changed meanwhile.'])->save();

    expect(fn () => $act($reply, $seen))->toThrow(fn (OutcomeReplyProblem $e) => expect($e->reason)->toBe('changed'));

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft)
        ->and($reply->fresh()->body)->toBe('Changed meanwhile.');
})->with([
    'discard' => [fn ($reply, $seen) => app(DiscardOutcomeReply::class)->handle($reply, $seen)],
    'edit' => [fn ($reply, $seen) => app(EditOutcomeReply::class)->handle($reply, 'My edit.', outcomeDeveloper(), $seen)],
]);

it('discards and edits when the fingerprint still matches', function () {
    $reply = prepare(openReport(), 'Fixed.');
    app(EditOutcomeReply::class)->handle($reply, 'Edited.', outcomeDeveloper(), $reply->fresh()->fingerprint());
    app(DiscardOutcomeReply::class)->handle($reply, $reply->fresh()->fingerprint());

    expect($reply->fresh()->body)->toBe('Edited.')->and($reply->fresh()->state)->toBe(PreparedReplyState::Discarded);
});

it('discards a reply whose old image is on a disk that fails', function () {
    $reply = replyWithImage();
    $reply->forceFill(['image_disk' => 'no-such-disk'])->save();
    Exceptions::fake();

    app(DiscardOutcomeReply::class)->handle($reply);

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Discarded)
        ->and($reply->fresh()->image_path)->toBeNull();
    Exceptions::assertReportedCount(1);
});

it('names every index of the replies table, short enough for a table prefix', function () {
    $names = collect(Schema::getIndexes('feedback_prepared_replies'))->reject(fn (array $index) => $index['primary'])->pluck('name')->sort()->values();

    expect($names->all())->toBe([
        'feedback_prepared_replies_approved_by_index',
        'feedback_prepared_replies_item_state_index',
        'feedback_prepared_replies_prepared_by_index',
    ])->and($names->max(fn (string $name) => strlen($name)))->toBeLessThanOrEqual(48);
});
