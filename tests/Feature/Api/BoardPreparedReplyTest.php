<?php

use Illuminate\Support\Facades\{Cache, Gate, Notification};
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Actions\{EditOutcomeReply, SendOutcomeReply};
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Models\{FeedbackItem, FeedbackPreparedReply, FeedbackRead};
use YousefAman\FeedbackBoard\Notifications\FeedbackResolvedNotification;
use YousefAman\FeedbackBoard\Tests\TestUser;

/** Acts on the prepared reply as the board showed it: with its fingerprint. */
function actOnPrepared(FeedbackPreparedReply $reply, string $action, array $body = []): TestResponse
{
    return test()->postJson(
        route('feedback-board.api.v1.board.reports.prepared.'.$action, $reply->feedback_item_id),
        $body + ['fingerprint' => $reply->fingerprint(), ...($action === 'edit' ? ['body' => 'My words.'] : [])],
    );
}

dataset('prepared actions', ['send', 'approve', 'edit', 'discard']);

beforeEach(function () {
    onCeiling('drafts');
    Notification::fake();
    $this->dev = TestUser::create(['name' => 'Dana', 'email' => 'dana@x.com']);
    $this->sara = TestUser::create(['name' => 'Sara', 'email' => 'sara@x.com']);
    $this->reply = prepare($this->item = openReport(), 'Fixed.', draftsKey($this->sara, 'laptop'));
    $this->actingAs($this->dev);
});

it('sends the reply, which ends the report', function () {
    actOnPrepared($this->reply, 'send')
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.status', 'resolved')
        ->assertJsonPath('data.prepared', null)
        ->assertJsonPath('data.feed', fn (array $feed) => collect($feed)->contains(fn (array $entry) => $entry['kind'] === 'comment'
            && $entry['body'] === 'Fixed.' && $entry['name'] === 'Dana' && $entry['written_by'] === ['name' => 'Sara', 'key' => 'laptop']));

    expect($this->reply->fresh()->state)->toBe(PreparedReplyState::Sent)
        ->and(FeedbackRead::sole()->reader_id)->toBe($this->dev->id);
    Notification::assertSentToTimes($this->item->reporter, FeedbackResolvedNotification::class, 1);
});

it('approves the reply, to be sent when the fix is live', function () {
    actOnPrepared($this->reply, 'approve')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.prepared.state', 'approved')
        ->assertJsonPath('data.prepared.approved_by', 'Dana')
        ->assertJsonPath('data.status', 'in_progress');

    Notification::assertNothingSent();
});

it('changes the words', function () {
    $before = $this->reply->fingerprint();

    $prepared = actOnPrepared($this->reply, 'edit', ['body' => "  Fixed in 2.1.\n"])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('data.prepared');

    expect($prepared)->toMatchArray(['state' => 'draft', 'body' => 'Fixed in 2.1.'])
        ->and($prepared['fingerprint'])->not->toBe($before)->toBe($this->reply->fresh()->fingerprint());
});

it('discards the reply', function () {
    actOnPrepared($this->reply, 'discard')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.prepared', null)
        ->assertJsonPath('data.status', 'new');

    expect($this->reply->fresh()->state)->toBe(PreparedReplyState::Discarded);
});

it('checks the words', function (mixed $body) {
    config()->set('feedback-board.mcp.reply_max_chars', 20);

    actOnPrepared($this->reply, 'edit', ['body' => $body])->assertUnprocessable()->assertOnlyJsonValidationErrors(['body']);

    expect($this->reply->fresh()->body)->toBe('Fixed.');
})->with(['none' => [null], 'spaces' => ['  '], 'too long' => [str_repeat('a', 21)], 'a list' => [['Fixed']]]);

it('needs the fingerprint of the reply that was shown', function (string $action) {
    actOnPrepared($this->reply, $action, ['fingerprint' => null])->assertUnprocessable()->assertOnlyJsonValidationErrors(['fingerprint']);

    expect($this->reply->fresh()->state)->toBe(PreparedReplyState::Draft);
})->with('prepared actions');

it('refuses to act on a reply another developer has sent, and shows the report as it is', function (string $action) {
    app(SendOutcomeReply::class)->handle($this->reply->fresh(), 'board', $this->sara);
    Notification::fake();

    actOnPrepared($this->reply, $action)
        ->assertConflict()
        ->assertJsonPath('code', 'gone')
        ->assertJsonPath('message', __('feedback-board::feedback-board.outcomes.gone'))
        ->assertJsonPath('data.status', 'resolved')
        ->assertJsonPath('data.prepared', null);

    expect($this->reply->fresh())->state->toBe(PreparedReplyState::Sent)->body->toBe('Fixed.')
        ->and(FeedbackRead::sole()->reader_id)->toBe($this->dev->id);
    Notification::assertNothingSent();
})->with('prepared actions');

it('refuses to act on a reply another developer has changed, and shows the new one', function (string $action) {
    app(EditOutcomeReply::class)->handle($this->reply->fresh(), 'Fixed in 2.1.', $this->sara);

    $refusal = actOnPrepared($this->reply, $action)
        ->assertConflict()
        ->assertJsonPath('code', 'changed')
        ->assertJsonPath('message', __('feedback-board::feedback-board.outcomes.changed'))
        ->assertJsonPath('data.prepared.body', 'Fixed in 2.1.');

    expect($this->reply->fresh())->state->toBe(PreparedReplyState::Draft)->body->toBe('Fixed in 2.1.');
    Notification::assertNothingSent();

    // The fingerprint that came with the refusal is the one to act on.
    actOnPrepared($this->reply, $action, ['fingerprint' => $refusal->json('data.prepared.fingerprint')])->assertOk();
})->with('prepared actions');

it('refuses to act on a reply whose report has ended', function (string $action) {
    FeedbackItem::whereKey($this->item->id)->update(['status' => 'declined']);

    actOnPrepared($this->reply, $action)->assertConflict()->assertJsonPath('code', 'gone')->assertJsonPath('data.status', 'declined');
})->with('prepared actions');

it('refuses to act on a reply while agents may not end a report', function (string $action) {
    config()->set('feedback-board.mcp.outcomes', 'off');

    actOnPrepared($this->reply, $action)->assertConflict()->assertJsonPath('code', 'gone');

    expect($this->reply->fresh()->state)->toBe(PreparedReplyState::Draft);
})->with('prepared actions');

it('refuses with busy while another change to the reply is running', function (string $action) {
    Sleep::fake(syncWithCarbon: true);
    $lock = Cache::store(config('feedback-board.destinations.lock_store'))->lock('feedback-board:prepared:'.$this->item->id, 10);
    expect($lock->get())->toBeTrue();

    actOnPrepared($this->reply, $action)
        ->assertConflict()
        ->assertJsonPath('code', 'busy')
        ->assertJsonPath('message', __('feedback-board::feedback-board.outcomes.busy'))
        ->assertJsonPath('data.prepared.fingerprint', $this->reply->fingerprint());

    expect($this->reply->fresh())->state->toBe(PreparedReplyState::Draft)->body->toBe('Fixed.');
})->with('prepared actions');

it('refuses the send of someone who has just stopped being a developer', function () {
    $may = true;
    Gate::before(function ($user, string $ability) use (&$may) {
        return $ability === 'feedback-board.manage' && ! $may ? false : null;
    });
    // The request is let in; the right is gone by the time the reply would leave.
    FeedbackPreparedReply::retrieved(function () use (&$may) {
        $may = false;
    });

    actOnPrepared($this->reply, 'send')
        ->assertConflict()
        ->assertJsonPath('code', 'approver_gone')
        ->assertJsonPath('message', __('feedback-board::feedback-board.outcomes.approver_gone'))
        ->assertJsonPath('data.prepared.state', 'draft');

    expect($this->item->fresh()->status)->toBe(FeedbackStatus::New);
    Notification::assertNothingSent();
});
