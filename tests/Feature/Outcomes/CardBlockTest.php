<?php

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Illuminate\Support\Facades\{Cache, Gate, Notification, Schema, Storage};
use YousefAman\FeedbackBoard\Services\PendingFixImage;
use YousefAman\FeedbackBoard\Actions\{EditOutcomeReply, SendOutcomeReply};
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Livewire\{FeedbackDetail, FeedbackItemModal, FeedbackKanban};
use YousefAman\FeedbackBoard\Tests\TestUser;

function card($item, $user = null)
{
    return Livewire::actingAs($user ?? outcomeDeveloper('me@x.com'))->test(FeedbackDetail::class, ['item' => $item]);
}

it('shows a draft with its four buttons', function () {
    onCeiling('drafts');
    prepare($item = openReport(), 'Fixed. Try again.', key: draftsKey(TestUser::create(['name' => 'Sara', 'email' => 'sara@x.com']), name: 'laptop'));

    card($item)
        ->assertSee('Reply ready')->assertSee('not reviewed yet')->assertSee('Fixed. Try again.')
        ->assertSee('laptop')->assertSee('Resolved')
        ->assertSeeHtml('wire:click="sendPrepared"')->assertSeeHtml('wire:click="approvePrepared"')
        ->assertSeeHtml('wire:click="editPrepared"')->assertSeeHtml('wire:click="discardPrepared"');
});

it('escapes the reply body', function () {
    onCeiling('drafts');
    prepare($item = openReport(), 'Try <b>this</b> now');

    card($item)->assertDontSeeHtml('<b>this</b>')->assertSeeHtml('&lt;b&gt;this&lt;/b&gt;');
});

it('shows an approved reply with its approver and three buttons', function () {
    onCeiling('drafts');
    approve(prepare($item = openReport(), 'Fixed.'), outcomeDeveloper('approver@x.com'));

    card($item)
        ->assertSee('waiting for the fix')->assertSee('approved by Dev')->assertSee('Fix is live, send')
        ->assertSeeHtml('wire:click="editPrepared"')->assertSeeHtml('wire:click="discardPrepared"')
        ->assertDontSee('Approve, send when live')->assertDontSeeHtml('wire:click="approvePrepared"');
});

it('offers no approval for a declined or closed draft', function (FeedbackStatus $outcome) {
    onCeiling('drafts');
    prepare($item = openReport(), 'Not a bug.', outcome: $outcome);

    card($item)->assertSee($outcome->label())->assertDontSee('Approve, send when live');
})->with([FeedbackStatus::Declined, FeedbackStatus::Closed]);

it('asks before sending or discarding, naming the outcome', function () {
    onCeiling('drafts');
    prepare($item = openReport(), 'Fixed.');
    $send = 'Send this reply to the reporter and mark the report Resolved? The reporter is notified.';

    card($item)
        ->assertSeeHtml('wire:click="sendPrepared" wire:confirm="'.$send.'"')
        ->assertSeeHtml('wire:click="discardPrepared" wire:confirm="Discard this prepared reply?"');
});

it('asks before the send of an approved reply', function () {
    onCeiling('drafts');
    approve(prepare($item = openReport(), 'Fixed.'));

    card($item)->assertSeeHtml('wire:click="sendPrepared" wire:confirm="Send this reply to the reporter and mark the report Resolved?');
});

it('sends a draft for the developer who pressed', function () {
    Notification::fake();
    onCeiling('drafts');
    $reply = prepare($item = openReport(), 'Fixed.');

    card($item, $me = outcomeDeveloper('me@x.com'))->call('sendPrepared');

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Sent)
        ->and($reply->fresh()->approvedBy->is($me))->toBeTrue()
        ->and($item->fresh()->status)->toBe(FeedbackStatus::Resolved)
        ->and($item->comments()->latest('id')->first()->author->is($me))->toBeTrue();
});

it('sends an approved reply with the pressing developer as approver', function () {
    Notification::fake();
    onCeiling('drafts');
    $reply = approve(prepare($item = openReport(), 'Fixed.'), outcomeDeveloper('first@x.com'));

    card($item, $me = outcomeDeveloper('me@x.com'))->call('sendPrepared');

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Sent)
        ->and($reply->fresh()->approvedBy->is($me))->toBeTrue();
});

it('approves from the board and starts the work', function () {
    onCeiling('drafts');
    $reply = prepare($item = openReport(), 'Fixed.');

    card($item, $me = outcomeDeveloper('me@x.com'))->call('approvePrepared')->assertDispatched('feedback-updated');

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Approved)
        ->and($reply->fresh()->approved_via)->toBe('board')
        ->and($reply->fresh()->approvedBy->is($me))->toBeTrue()
        ->and($item->fresh()->status)->toBe(FeedbackStatus::InProgress);
});

it('edits a draft and keeps it a draft', function () {
    onCeiling('drafts');
    $reply = prepare($item = openReport(), 'Fixed.');

    card($item)->call('editPrepared')
        ->assertSet('editingPrepared', true)->assertSet('preparedBody', 'Fixed.')
        ->set('preparedBody', 'Fixed, really.')->call('savePrepared')
        ->assertSet('editingPrepared', false)->assertSee('Fixed, really.');

    expect($reply->fresh()->body)->toBe('Fixed, really.')->and($reply->fresh()->state)->toBe(PreparedReplyState::Draft);
});

it('keeps an approved reply approved, with the editor as approver', function () {
    onCeiling('drafts');
    $reply = approve(prepare($item = openReport(), 'Fixed.'), outcomeDeveloper('first@x.com'));

    card($item, $me = outcomeDeveloper('me@x.com'))->call('editPrepared')->set('preparedBody', 'Edited.')->call('savePrepared');

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Approved)
        ->and($reply->fresh()->approvedBy->is($me))->toBeTrue();
});

it('rejects a body over the length limit and keeps editing', function () {
    onCeiling('drafts');
    config()->set('feedback-board.mcp.reply_max_chars', 10);
    $reply = prepare($item = openReport(), 'Short.');

    card($item)->call('editPrepared')->set('preparedBody', str_repeat('x', 11))->call('savePrepared')
        ->assertHasErrors('preparedBody')->assertSet('editingPrepared', true);

    expect($reply->fresh()->body)->toBe('Short.');
});

it('cancels an edit', function () {
    onCeiling('drafts');
    $reply = prepare($item = openReport(), 'Fixed.');

    card($item)->call('editPrepared')->set('preparedBody', 'Other')->call('cancelPreparedEdit')
        ->assertSet('editingPrepared', false)->assertSet('preparedBody', '');

    expect($reply->fresh()->body)->toBe('Fixed.');
});

it('discards a reply', function () {
    onCeiling('drafts');
    $reply = prepare($item = openReport(), 'Fixed.');

    card($item)->call('discardPrepared')->assertDispatched('feedback-updated')->assertDontSee('Reply ready');

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Discarded);
});

it('says the reply is gone when it was sent or discarded meanwhile', function (string $method) {
    onCeiling('drafts');
    $reply = prepare($item = openReport(), 'Fixed.');
    $component = card($item);
    $reply->forceFill(['state' => PreparedReplyState::Discarded])->save();

    $component->call($method)->assertSee('This reply is no longer waiting.');

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Discarded);
})->with(['sendPrepared', 'approvePrepared', 'discardPrepared']);

it('says the reply is gone when the report closed meanwhile', function () {
    onCeiling('drafts');
    prepare($item = openReport(), 'Fixed.');
    $component = card($item);
    $item->forceFill(['status' => FeedbackStatus::Closed])->save();

    $component->call('sendPrepared')->assertSee('This reply is no longer waiting.');
});

it('returns to the draft when the approver is no longer a developer', function () {
    onCeiling('drafts');
    $reply = approve(prepare($item = openReport(), 'Fixed.'));
    $component = card($item);
    $calls = 0;
    Gate::define('feedback-board.manage', function () use (&$calls) { return ++$calls === 1; }); // the guard passes, the send finds the access gone

    $component->call('sendPrepared')->assertSee('no longer a developer')->assertSee('not reviewed yet');

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft);
});

it('answers 403 to every method for a non-developer', function (string $method) {
    onCeiling('drafts');
    prepare($item = openReport(), 'Fixed.');
    $component = card($item);
    FeedbackBoard::resolveDevelopersUsing(fn ($user) => false);

    $component->call($method)->assertForbidden();
})->with(['sendPrepared', 'approvePrepared', 'editPrepared', 'savePrepared', 'cancelPreparedEdit', 'discardPrepared']);

it('marks the sent comment in the developer feed only', function () {
    Notification::fake();
    onCeiling('drafts');
    $sara = TestUser::create(['name' => 'Sara', 'email' => 'sara@x.com']);
    prepare($item = openReport(), 'Fixed.', draftsKey($sara, name: 'laptop'));

    card($item)->call('sendPrepared')->assertSee("Written by Sara's agent (laptop)");

    $reporter = TestUser::where('email', 'reporter@x.com')->first();
    Livewire::actingAs($reporter)->test(FeedbackItemModal::class, ['item' => $item->fresh()])->assertDontSee('Written by');
});

it('shows nothing and reads nothing about replies with the ceiling off', function () {
    onCeiling('off');
    $item = openReport();
    Schema::drop('feedback_prepared_replies');

    card($item)->assertOk()->assertDontSee('Reply ready')->assertDontSee('Written by');
    Livewire::actingAs(outcomeDeveloper('me@x.com'))->test(FeedbackKanban::class)->assertOk()->assertDontSee('Reply ready');
});

function imageUrl($reply): string
{
    return route('feedback-board.prepared-replies.image', ['preparedReply' => $reply, 'v' => substr(sha1((string) $reply->image_path), 0, 12)]);
}

it('changes the image address when the image is replaced', function () {
    $reply = replyWithImage();
    $first = imageUrl($reply);

    PendingFixImage::store($reply, UploadedFile::fake()->image('second.png'));
    $reply = $reply->fresh();

    expect(imageUrl($reply))->not->toBe($first);
    card($reply->item)->assertSeeHtml(str_replace('&', '&amp;', imageUrl($reply)))->assertDontSeeHtml(str_replace('&', '&amp;', $first));
    $this->actingAs(outcomeDeveloper('me@x.com'))->get(imageUrl($reply))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
});

it('answers the developer image route with 404 and no query while the ceiling is off', function () {
    onCeiling('off');
    Schema::drop('feedback_prepared_replies');

    $this->actingAs(outcomeDeveloper('me@x.com'))->get(route('feedback-board.prepared-replies.image', ['preparedReply' => 1]))->assertNotFound();
});

it('shows the pending image through the developer route', function () {
    $reply = replyWithImage();

    card($reply->item)->assertSeeHtml('src="'.str_replace('&', '&amp;', imageUrl($reply)).'"')->assertSee('Screenshot attached to the reply');
});

it('shows no image when the reply has none', function () {
    onCeiling('drafts');
    prepare($item = openReport(), 'Fixed.');

    card($item)->assertDontSee('Screenshot attached to the reply');
});

it('serves the pending image to a developer only', function () {
    $reply = replyWithImage();
    $url = route('feedback-board.prepared-replies.image', $reply);

    $this->actingAs(outcomeDeveloper('me@x.com'))->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->actingAs($reply->item->reporter)->get($url)->assertForbidden();
});

it('answers 404 for a reply without an image or whose file is gone', function () {
    [$reply] = replyWithUploadLink();
    $url = route('feedback-board.prepared-replies.image', $reply);
    $dev = outcomeDeveloper('me@x.com');

    $this->actingAs($dev)->get($url)->assertNotFound();

    PendingFixImage::store($reply, UploadedFile::fake()->image('after.png'));
    Storage::disk('local')->delete($reply->fresh()->image_path);

    $this->actingAs($dev)->get($url)->assertNotFound();
});

it('refuses to send a reply replaced after the card showed it, and sends the new one once shown', function () {
    Notification::fake();
    onCeiling('drafts');
    $first = prepare($item = openReport(), 'Text the developer read.');
    $component = card($item)->assertSee('Text the developer read.');

    $second = prepare($item, 'Text nobody read.');

    $component->call('sendPrepared')
        ->assertSee('This reply changed since it was shown. Review it again.')
        ->assertSee('Text nobody read.');

    expect($first->fresh()->state)->toBe(PreparedReplyState::Discarded)
        ->and($second->fresh()->state)->toBe(PreparedReplyState::Draft)
        ->and($item->comments()->count())->toBe(0)
        ->and($item->fresh()->status)->toBe(FeedbackStatus::New);
    Notification::assertNothingSent();

    $component->call('sendPrepared')->assertDontSee('This reply changed since it was shown.');

    expect($second->fresh()->state)->toBe(PreparedReplyState::Sent)
        ->and($item->comments()->latest('id')->first()->body)->toBe('Text nobody read.');
});

it('refuses to send an image uploaded after the card showed the reply', function () {
    Notification::fake();
    [$reply] = replyWithUploadLink();
    $component = card($reply->item)->assertDontSee('Screenshot attached to the reply');

    PendingFixImage::store($reply->fresh(), UploadedFile::fake()->image('unseen.png'));

    $component->call('sendPrepared')
        ->assertSee('This reply changed since it was shown. Review it again.')
        ->assertSee('Screenshot attached to the reply');

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft)
        ->and($reply->item->comments()->count())->toBe(0);
    Notification::assertNothingSent();
});

it('refuses to send when the outcome changed after the card showed the reply', function () {
    onCeiling('drafts');
    $reply = prepare($item = openReport(), 'Fixed.');
    $component = card($item)->assertSee('Resolved');
    $reply->forceFill(['outcome' => FeedbackStatus::Declined])->save();

    $component->call('sendPrepared')->assertSee('This reply changed since it was shown. Review it again.');

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft)
        ->and($item->comments()->count())->toBe(0)
        ->and($item->fresh()->status)->toBe(FeedbackStatus::New);
});

it('refuses to approve or discard a reply replaced after the card showed it', function (string $method) {
    onCeiling('drafts');
    prepare($item = openReport(), 'Text the developer read.');
    $component = card($item);
    $second = prepare($item, 'Text nobody read.');

    $component->call($method)->assertSee('This reply changed since it was shown. Review it again.');

    expect($second->fresh()->state)->toBe(PreparedReplyState::Draft)
        ->and($second->fresh()->approved_at)->toBeNull()
        ->and($item->fresh()->status)->toBe(FeedbackStatus::New);
})->with(['approvePrepared', 'discardPrepared']);

it('refuses to save an edit over a reply replaced while editing', function () {
    onCeiling('drafts');
    prepare($item = openReport(), 'Fixed.');
    $component = card($item)->call('editPrepared');
    $second = prepare($item, 'Not planned.', outcome: FeedbackStatus::Declined);

    $component->set('preparedBody', 'My edit.')->call('savePrepared')
        ->assertSee('This reply changed since it was shown. Review it again.')
        ->assertSet('editingPrepared', false)
        ->assertSee('Not planned.');

    expect($second->fresh()->body)->toBe('Not planned.');
});

it('opens no edit on a reply replaced after the card showed it, and shows the new one', function () {
    onCeiling('drafts');
    prepare($item = openReport(), 'Fixed.');
    $component = card($item);
    prepare($item, 'Text nobody read.');

    $component->call('editPrepared')
        ->assertSee('This reply changed since it was shown. Review it again.')
        ->assertSet('editingPrepared', false)->assertSee('Text nobody read.');

    $component->call('editPrepared')->assertSet('editingPrepared', true)->assertSet('preparedBody', 'Text nobody read.');
});

it('refuses "Fix is live, send" after another developer edited the approved reply', function () {
    Notification::fake();
    onCeiling('drafts');
    $reply = approve(prepare($item = openReport(), 'Fixed.'));
    $component = card($item)->assertSee('Fix is live, send');
    app(EditOutcomeReply::class)->handle($reply->fresh(), 'Fixed, with a caveat.', outcomeDeveloper('other@x.com'));

    $component->call('sendPrepared')
        ->assertSee('This reply changed since it was shown. Review it again.')
        ->assertSee('Fixed, with a caveat.');

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Approved)
        ->and($item->comments()->count())->toBe(0);
    Notification::assertNothingSent();
});

function holdReplyLock($item): Lock
{
    Sleep::fake(syncWithCarbon: true);
    $lock = Cache::store(config('feedback-board.destinations.lock_store'))->lock('feedback-board:prepared:'.$item->id, 10);
    expect($lock->get())->toBeTrue();

    return $lock;
}

it('says the reply is busy while another change holds it', function (string $method) {
    onCeiling('drafts');
    $reply = prepare($item = openReport(), 'Fixed.');
    $component = card($item);
    $lock = holdReplyLock($item);

    try {
        $component->call($method)->assertOk()->assertSee('Another change to this reply is in progress. Try again in a moment.');
    } finally {
        $lock->release();
    }

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft);
})->with(['sendPrepared', 'approvePrepared', 'discardPrepared']);

it('keeps the edit open when saving finds the reply busy', function () {
    onCeiling('drafts');
    $reply = prepare($item = openReport(), 'Fixed.');
    $component = card($item)->call('editPrepared')->set('preparedBody', 'My edit.');
    $lock = holdReplyLock($item);

    try {
        $component->call('savePrepared')->assertOk()
            ->assertSee('Another change to this reply is in progress. Try again in a moment.')
            ->assertSet('editingPrepared', true)->assertSet('preparedBody', 'My edit.');
    } finally {
        $lock->release();
    }

    expect($reply->fresh()->body)->toBe('Fixed.');
});

it('asks to try again when a card is moved to an ending column while its reply is held', function () {
    Notification::fake();
    onCeiling('drafts');
    $reply = prepare($item = openReport(), 'Fixed.');
    $board = Livewire::actingAs(outcomeDeveloper('me@x.com'))->test(FeedbackKanban::class);
    $lock = holdReplyLock($item);

    try {
        $board->call('moveTo', $item->id, 'resolved', 'new')->assertOk()
            ->assertSeeHtml('role="alert">Try again in a moment.</p>')
            ->assertViewHas('columns', fn ($columns) => $columns['new']->contains($item) && $columns['resolved']->isEmpty());
    } finally {
        $lock->release();
    }

    expect($item->fresh()->status)->toBe(FeedbackStatus::New)
        ->and($item->activities()->count())->toBe(0)
        ->and($reply->fresh()->state)->toBe(PreparedReplyState::Draft);
    Notification::assertNothingSent();

    $board->call('moveTo', $item->id, 'resolved', 'new')->assertHasNoErrors()->assertDontSee('Try again in a moment.');

    expect($item->fresh()->status)->toBe(FeedbackStatus::Resolved)
        ->and($reply->fresh()->state)->toBe(PreparedReplyState::Discarded);
});

it('asks to try again when the status is changed in the card while its reply is held, and puts the list back', function () {
    Notification::fake();
    onCeiling('drafts');
    $reply = prepare($item = openReport(), 'Fixed.');
    $busy = 'Another change to this reply is in progress. Try again in a moment.';
    $component = card($item)->assertSeeHtml('wire:key="status-0" data-shown="new"');
    $lock = holdReplyLock($item);

    try {
        $component->call('changeStatus', 'resolved', 'new')->assertOk()->assertSee($busy)
            ->assertSeeHtml('wire:key="status-1" data-shown="new"')
            ->assertSeeHtml('<option value="new" selected>')->assertDontSeeHtml('<option value="resolved" selected>')
            // The second pick of the same option must draw a new list again.
            ->call('changeStatus', 'resolved', 'new')->assertSee($busy)->assertSeeHtml('wire:key="status-2" data-shown="new"');
    } finally {
        $lock->release();
    }

    expect($component->get('item')->status)->toBe(FeedbackStatus::New)
        ->and($item->fresh()->status)->toBe(FeedbackStatus::New)
        ->and($item->activities()->count())->toBe(0)
        ->and($reply->fresh()->state)->toBe(PreparedReplyState::Draft);
    Notification::assertNothingSent();

    $component->call('changeStatus', 'resolved', 'new')->assertHasNoErrors()->assertDontSee($busy)
        ->assertSeeHtml('<option value="resolved" selected>');

    expect($item->fresh()->status)->toBe(FeedbackStatus::Resolved)
        ->and($reply->fresh()->state)->toBe(PreparedReplyState::Discarded);
});

it('drops the busy message when a later status change of the same request goes through', function () {
    onCeiling('drafts');
    prepare($item = openReport(), 'Fixed.');
    $component = card($item);
    $lock = holdReplyLock($item);
    $pick = fn (string $status) => ['method' => 'changeStatus', 'params' => [$status, 'new'], 'path' => ''];

    try {
        $component->update(calls: [$pick('resolved'), $pick('in_review')])->assertOk()
            ->assertDontSee('Another change to this reply is in progress.')
            ->assertSeeHtml('<option value="in_review" selected>');
    } finally {
        $lock->release();
    }

    expect($item->fresh()->status)->toBe(FeedbackStatus::InReview);
});

it('still sends a terminal approval from the card after the ceiling is lowered to drafts', function () {
    onCeiling('send');
    $reply = approve(prepare($item = openReport(), 'Fixed.'), outcomeDeveloper('approver@x.com'), 'terminal');
    config()->set('feedback-board.mcp.outcomes', 'drafts');

    card($item, outcomeDeveloper('me@x.com'))->call('sendPrepared');

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Sent)
        ->and($reply->fresh()->sent_via)->toBe('board')
        ->and($item->fresh()->status)->toBe(FeedbackStatus::Resolved);
});
