<?php

use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Illuminate\Support\Facades\{Gate, Notification, Schema, Storage};
use YousefAman\FeedbackBoard\Services\PendingFixImage;
use YousefAman\FeedbackBoard\Actions\SendOutcomeReply;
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

it('still sends a terminal approval from the card after the ceiling is lowered to drafts', function () {
    onCeiling('send');
    $reply = approve(prepare($item = openReport(), 'Fixed.'), outcomeDeveloper('approver@x.com'), 'terminal');
    config()->set('feedback-board.mcp.outcomes', 'drafts');

    card($item, outcomeDeveloper('me@x.com'))->call('sendPrepared');

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Sent)
        ->and($reply->fresh()->sent_via)->toBe('board')
        ->and($item->fresh()->status)->toBe(FeedbackStatus::Resolved);
});
