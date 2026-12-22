<?php

use Illuminate\Support\Facades\{Event, Notification, Storage};
use YousefAman\FeedbackBoard\Actions\{EditOutcomeReply, ReplyToFeedback, SendOutcomeReply, TransitionStatus};
use YousefAman\FeedbackBoard\Enums\{AuthorRole, FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Events\{FeedbackReplied, FeedbackStatusChanged};
use YousefAman\FeedbackBoard\Models\{FeedbackItem, FeedbackPreparedReply};
use YousefAman\FeedbackBoard\Notifications\{FeedbackClosedNotification, FeedbackRepliedNotification, FeedbackResolvedNotification};
use YousefAman\FeedbackBoard\Support\OutcomeReplyProblem;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;

beforeEach(fn () => onCeiling('drafts'));

function sendReply(FeedbackPreparedReply $reply, string $via = 'board', $approver = null)
{
    return app(SendOutcomeReply::class)->handle($reply, $via, $approver);
}

it('sends one comment, one status change and one notification', function () {
    Notification::fake();
    $reply = approve(prepare($item = openReport(), 'Fixed. Try again.'), $dev = outcomeDeveloper());

    $comment = sendReply($reply);

    expect($comment->body)->toBe('Fixed. Try again.')
        ->and($comment->author_role)->toBe(AuthorRole::Developer)
        ->and($comment->is_internal)->toBeFalse()
        ->and($comment->author->is($dev))->toBeTrue()
        ->and($item->fresh()->status)->toBe(FeedbackStatus::Resolved)
        ->and($item->fresh()->resolved_at)->not->toBeNull()
        ->and($reply->fresh()->state)->toBe(PreparedReplyState::Sent)
        ->and($reply->fresh()->sent_via)->toBe('board')
        ->and($reply->fresh()->feedback_comment_id)->toBe($comment->id);

    Notification::assertSentToTimes($item->reporter, FeedbackResolvedNotification::class, 1);
    Notification::assertNotSentTo($item->reporter, FeedbackRepliedNotification::class);
    Notification::assertSentTo($item->reporter, FeedbackResolvedNotification::class,
        fn ($n) => str_contains(implode("\n", $n->toMail($item->reporter)->introLines), 'Fixed. Try again.')
            && $n->toArray($item->reporter)['feedback_comment_id'] === $comment->id);
});

it('dispatches both events once, the reply event without a reporter notification', function () {
    Notification::fake();
    $replied = [];
    $changed = [];
    Event::listen(FeedbackReplied::class, function ($e) use (&$replied) { $replied[] = $e; });
    Event::listen(FeedbackStatusChanged::class, function ($e) use (&$changed) { $changed[] = $e; });

    $reply = approve(prepare(openReport(), 'Done.'));
    $changed = [];

    $comment = sendReply($reply);

    expect($replied)->toHaveCount(1)->and($replied[0]->notifyReporter)->toBeFalse()
        ->and($changed)->toHaveCount(1)->and($changed[0]->reply->is($comment))->toBeTrue();
});

it('sends the closed notification with the reply for declined and closed', function (FeedbackStatus $outcome) {
    Notification::fake();
    $item = openReport();

    sendReply(approve(prepare($item, 'Not planned.', outcome: $outcome)));

    expect($item->fresh()->status)->toBe($outcome);
    Notification::assertSentToTimes($item->reporter, FeedbackClosedNotification::class, 1);
    Notification::assertSentTo($item->reporter, FeedbackClosedNotification::class,
        fn ($n) => $n->status === $outcome && str_contains(implode("\n", $n->toMail($item->reporter)->introLines), 'Not planned.'));
    Notification::assertNotSentTo($item->reporter, FeedbackRepliedNotification::class);
})->with([FeedbackStatus::Declined, FeedbackStatus::Closed]);

it('stamps a resolving reply with the time of the resolution, and any other with its own', function (FeedbackStatus $outcome) {
    Notification::fake();
    $this->freezeSecond();
    $reply = approve(prepare($item = openReport(), 'Done.', outcome: $outcome));
    $started = now();
    Event::listen(FeedbackReplied::class, function () { $this->travel(1)->seconds(); });

    sendReply($reply);

    $resolved = $item->fresh()->resolved_at;
    expect(now()->equalTo($started->copy()->addSecond()))->toBeTrue()
        ->and($resolved === null)->toBe($outcome !== FeedbackStatus::Resolved)
        ->and($reply->fresh()->sent_at)->toEqual($resolved ?? $started)
        ->and($reply->sent_at)->toEqual($resolved ?? $started);
})->with([FeedbackStatus::Resolved, FeedbackStatus::Declined]);

it('makes the passed approver the approver and the comment author', function () {
    Notification::fake();
    $reply = prepare($item = openReport(), 'Fixed.');
    $dev = outcomeDeveloper('sender@x.com');

    $comment = sendReply($reply, 'board', $dev);

    $fresh = $reply->fresh();
    expect($comment->author->is($dev))->toBeTrue()
        ->and($fresh->approvedBy->is($dev))->toBeTrue()
        ->and($fresh->approved_via)->toBe('board')
        ->and($fresh->approved_at)->not->toBeNull()
        ->and($fresh->state)->toBe(PreparedReplyState::Sent);
});

it('refuses a draft sent without an approver and writes nothing', function () {
    $reply = prepare($item = openReport(), 'Fixed.');

    expect(fn () => sendReply($reply))->toThrow(fn (OutcomeReplyProblem $e) => $e->reason === 'only_draft')
        ->and($reply->fresh()->state)->toBe(PreparedReplyState::Draft)
        ->and($item->comments()->count())->toBe(0)
        ->and($item->fresh()->status)->toBe(FeedbackStatus::New);
});

it('returns the reply to draft and sends nothing when the approver lost access', function () {
    Notification::fake();
    $reply = approve(prepare($item = openReport(), 'Fixed.'), outcomeDeveloper('gone@x.com'));
    FeedbackBoard::resolveDevelopersUsing(fn ($user) => $user->email === 'other@x.com');

    expect(fn () => sendReply($reply))->toThrow(fn (OutcomeReplyProblem $e) => $e->reason === 'approver_gone');

    $fresh = $reply->fresh();
    expect($fresh->state)->toBe(PreparedReplyState::Draft)->and($fresh->approved_by_id)->toBeNull()
        ->and($item->comments()->count())->toBe(0);
    Notification::assertNothingSent();
});

it('returns the reply to draft when the approver was deleted', function () {
    $approver = outcomeDeveloper('gone@x.com');
    $reply = approve(prepare($item = openReport(), 'Fixed.'), $approver);
    $approver->delete();

    expect(fn () => sendReply($reply))->toThrow(fn (OutcomeReplyProblem $e) => $e->reason === 'approver_gone')
        ->and($reply->fresh()->state)->toBe(PreparedReplyState::Draft)
        ->and($item->comments()->count())->toBe(0);
});

it('sends only once', function () {
    Notification::fake();
    $reply = approve(prepare($item = openReport(), 'Fixed.'));

    sendReply($reply);

    expect(fn () => sendReply($reply))->toThrow(fn (OutcomeReplyProblem $e) => $e->reason === 'not_active')
        ->and($item->comments()->count())->toBe(1);
    Notification::assertSentToTimes($item->reporter, FeedbackResolvedNotification::class, 1);
});

it('refuses a discarded reply', function () {
    $reply = approve(prepare($item = openReport(), 'Fixed.'));
    $reply->update(['state' => PreparedReplyState::Discarded]);

    expect(fn () => sendReply($reply))->toThrow(fn (OutcomeReplyProblem $e) => $e->reason === 'not_active')
        ->and($item->comments()->count())->toBe(0);
});

it('discards the reply when the report is no longer open', function () {
    $reply = approve(prepare($item = openReport(), 'Fixed.'));
    $item->forceFill(['status' => FeedbackStatus::Closed])->save();

    expect(fn () => sendReply($reply))->toThrow(fn (OutcomeReplyProblem $e) => $e->reason === 'not_open')
        ->and($reply->fresh()->state)->toBe(PreparedReplyState::Discarded);
});

it('sends nothing when a developer ends the report between the check and the send', function (FeedbackStatus $to, string $mail) {
    Notification::fake();
    $reply = approve(replyWithImage());
    [$item, $path] = [$reply->item, $reply->image_path];
    $closer = outcomeDeveloper('closer@x.com');
    beforeNextTransaction(moveInTheGap($item, $closer, $to));

    expect(fn () => sendReply($reply))->toThrow(fn (OutcomeReplyProblem $e) => expect($e->reason)->toBe('not_open')
        ->and($e->getMessage())->toContain('is '.$to->value));

    $fresh = $reply->fresh();
    expect($fresh->state)->toBe(PreparedReplyState::Discarded)
        ->and($fresh->sent_at)->toBeNull()
        ->and($fresh->image_path)->toBeNull()
        ->and(Storage::disk('local')->exists($path))->toBeFalse()
        ->and($item->comments()->count())->toBe(0)
        ->and($item->fresh()->status)->toBe($to)
        ->and($item->activities()->latest('id')->first()->actor_id)->toBe($closer->id);
    Notification::assertSentToTimes($item->reporter, $mail, 1);
    Notification::assertCount(1);
})->with([
    'resolved' => [FeedbackStatus::Resolved, FeedbackResolvedNotification::class],
    'closed' => [FeedbackStatus::Closed, FeedbackClosedNotification::class],
]);

it('sends nothing when the report was ended and reopened between the check and the send', function () {
    Notification::fake();
    $reply = approve(prepare($item = openReport(), 'Fixed.'));
    beforeNextTransaction(moveInTheGap($item, outcomeDeveloper('closer@x.com'), FeedbackStatus::Closed, FeedbackStatus::New));

    expect(fn () => sendReply($reply))->toThrow(fn (OutcomeReplyProblem $e) => expect($e->reason)->toBe('not_active'));

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Discarded)
        ->and($reply->fresh()->sent_at)->toBeNull()
        ->and($item->comments()->count())->toBe(0)
        ->and($item->fresh()->status)->toBe(FeedbackStatus::New);
    Notification::assertNotSentTo($item->reporter, FeedbackResolvedNotification::class);
});

it('discards the reply when the app itself closes the report between the check and the send', function () {
    Notification::fake();
    $reply = approve(replyWithImage());
    [$item, $path] = [$reply->item, $reply->image_path];
    beforeNextTransaction(fn () => FeedbackItem::whereKey($item->id)->update(['status' => FeedbackStatus::Closed]));

    expect(fn () => sendReply($reply))->toThrow(fn (OutcomeReplyProblem $e) => expect($e->reason)->toBe('not_open'));

    $fresh = $reply->fresh();
    expect($fresh->state)->toBe(PreparedReplyState::Discarded)
        ->and($fresh->sent_at)->toBeNull()
        ->and($fresh->image_path)->toBeNull()
        ->and(Storage::disk('local')->exists($path))->toBeFalse()
        ->and($item->comments()->count())->toBe(0)
        ->and($item->fresh()->status)->toBe(FeedbackStatus::Closed);
    Notification::assertNothingSent();
});

it('stamps a resolving reply when a listener of the app resolved the report first', function () {
    Notification::fake();
    $reply = approve(prepare(openReport(), 'Fixed.'));
    Event::listen(FeedbackReplied::class, function ($e) { FeedbackItem::whereKey($e->comment->feedback_item_id)->update(['status' => FeedbackStatus::Resolved]); });

    $comment = sendReply($reply);

    $fresh = $reply->fresh();
    expect($fresh->state)->toBe(PreparedReplyState::Sent)
        ->and($fresh->sent_at)->not->toBeNull()
        ->and($fresh->feedback_comment_id)->toBe($comment->id);
});

it('still sends when the reporter was deleted', function () {
    Notification::fake();
    $reply = approve(prepare($item = openReport(), 'Fixed.'));
    $item->reporter->delete();

    sendReply($reply);

    expect($item->fresh()->status)->toBe(FeedbackStatus::Resolved)->and($item->comments()->count())->toBe(1);
    Notification::assertNothingSent();
});

it('keeps two notifications for a plain reply followed by a manual resolve', function () {
    Notification::fake();
    $item = openReport();
    $dev = outcomeDeveloper();

    app(ReplyToFeedback::class)->handle($item, 'Looking.', $dev, AuthorRole::Developer);
    app(TransitionStatus::class)->handle($item, FeedbackStatus::Resolved, $dev);

    Notification::assertSentToTimes($item->reporter, FeedbackRepliedNotification::class, 1);
    Notification::assertSentToTimes($item->reporter, FeedbackResolvedNotification::class, 1);
    Notification::assertSentTo($item->reporter, FeedbackResolvedNotification::class,
        fn ($n) => ! str_contains(implode("\n", $n->toMail($item->reporter)->introLines), 'Looking.'));
});

it('becomes the comment attachment when the reply is sent', function () {
    $reply = replyWithImage();
    $item = $reply->item;
    $path = $reply->image_path;
    $dev = outcomeDeveloper('sender@x.com');

    $comment = app(SendOutcomeReply::class)->handle(approve($reply, $dev), 'board');

    $attachment = $comment->attachments()->sole();
    expect($attachment->original_name)->toBe('after.png')
        ->and($attachment->mime)->toBe('image/png')
        ->and($attachment->path)->toBe($path)
        ->and($attachment->disk)->toBe('local')
        ->and($attachment->feedback_item_id)->toBe($item->id)
        ->and($reply->fresh()->image_path)->toBeNull()
        ->and(Storage::disk('local')->exists($path))->toBeTrue();

    $this->actingAs($item->reporter)->get(route('feedback-board.attachments.show', $attachment))->assertOk();
});


it('sends nothing when the reply changed since its fingerprint was taken', function () {
    Notification::fake();
    $reply = approve(prepare($item = openReport(), 'Fixed.'));
    $seen = $reply->fresh()->fingerprint();
    app(EditOutcomeReply::class)->handle($reply->fresh(), 'Fixed, edited.', outcomeDeveloper('editor@x.com'));

    expect(fn () => app(SendOutcomeReply::class)->handle($reply, 'board', outcomeDeveloper('sender@x.com'), $seen))
        ->toThrow(fn (OutcomeReplyProblem $e) => expect($e->reason)->toBe('changed'));

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Approved)
        ->and($reply->fresh()->body)->toBe('Fixed, edited.')
        ->and($item->comments()->count())->toBe(0)
        ->and($item->fresh()->status)->toBe(FeedbackStatus::InProgress);
    Notification::assertNothingSent();
});

it('does not discard a closed report\'s reply when the fingerprint no longer matches', function () {
    $reply = prepare($item = openReport(), 'Fixed.');
    $seen = $reply->fingerprint();
    $reply->forceFill(['body' => 'Other.'])->save();
    $item->forceFill(['status' => FeedbackStatus::Closed])->save();

    expect(fn () => app(SendOutcomeReply::class)->handle($reply, 'board', outcomeDeveloper(), $seen))
        ->toThrow(fn (OutcomeReplyProblem $e) => expect($e->reason)->toBe('changed'));

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft);
});

it('refuses to send a reply with an image approved from the terminal, and changes nothing', function () {
    Notification::fake();
    $reply = replyWithImage();
    $path = $reply->image_path;

    expect(fn () => sendReply($reply, 'terminal', outcomeDeveloper('approver@x.com')))
        ->toThrow(fn (OutcomeReplyProblem $e) => expect($e->reason)->toBe('has_image'));

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft)
        ->and($reply->fresh()->approved_at)->toBeNull()
        ->and($reply->fresh()->image_path)->toBe($path)
        ->and($reply->item->comments()->count())->toBe(0);
    Notification::assertNothingSent();
});

it('still releases a board-approved reply with an image from the terminal', function () {
    Notification::fake();
    $reply = approve(replyWithImage(), outcomeDeveloper('approver@x.com'), 'board');

    $comment = sendReply($reply, 'terminal');

    expect($comment->attachments()->count())->toBe(1)
        ->and($reply->fresh()->state)->toBe(PreparedReplyState::Sent);
});

it('puts the reply text in the database payload of the resolved and closed notifications', function (FeedbackStatus $outcome, string $class) {
    Notification::fake();
    $item = openReport();

    $comment = sendReply(approve(prepare($item, 'Fixed. Try again.', outcome: $outcome)));

    Notification::assertSentTo($item->reporter, $class, function ($n) use ($item, $comment) {
        $payload = $n->toArray($item->reporter);

        return $payload['reply'] === 'Fixed. Try again.' && $payload['feedback_comment_id'] === $comment->id;
    });
})->with([
    'resolved' => [FeedbackStatus::Resolved, FeedbackResolvedNotification::class],
    'declined' => [FeedbackStatus::Declined, FeedbackClosedNotification::class],
    'closed' => [FeedbackStatus::Closed, FeedbackClosedNotification::class],
]);

it('keeps the database payload without a reply key when the notification carries none', function () {
    $item = openReport();

    expect((new FeedbackResolvedNotification($item))->toArray($item->reporter))->not->toHaveKey('reply')
        ->and((new FeedbackClosedNotification($item, FeedbackStatus::Closed))->toArray($item->reporter))->not->toHaveKey('reply');
});
