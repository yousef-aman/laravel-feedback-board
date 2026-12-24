<?php

use Illuminate\Support\Facades\{Cache, Gate, Storage};
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Mcp\FeedbackBoardServer;
use YousefAman\FeedbackBoard\Mcp\Tools\ReleaseReply;
use YousefAman\FeedbackBoard\Mcp\TrustedClient;
use YousefAman\FeedbackBoard\Models\FeedbackAgentKey;
use YousefAman\FeedbackBoard\Services\PendingFixImage;

function release($dev, int $id)
{
    return FeedbackBoardServer::actingAs($dev)->tool(ReleaseReply::class, ['id' => $id]);
}

function trustFor(bool $trusted): void
{
    app()->instance(TrustedClient::class, new class($trusted) extends TrustedClient
    {
        public function __construct(private bool $answer) {}

        public function trusted(\Laravel\Mcp\Request $request): bool
        {
            return $this->answer;
        }
    });
}

it('sends a terminal-approved reply as the approver', function () {
    $key = $this->keyFor($dev = $this->developer(), 'send', 'send');
    trustFor(true);
    $item = openReport();
    $reply = approve(prepare($item, 'Fixed.', $key), $dev, 'terminal');

    release($dev, $item->id)->assertOk()->assertSee("Reply sent to the reporter; report {$item->id} is resolved.");

    $reply = $reply->fresh();
    expect($reply->state)->toBe(PreparedReplyState::Sent)
        ->and($reply->sent_via)->toBe('terminal')
        ->and($reply->approved_via)->toBe('terminal')
        ->and($item->comments()->firstOrFail()->author->is($dev))->toBeTrue()
        ->and($item->fresh()->status)->toBe(FeedbackStatus::Resolved);
});

it('sends a board-approved reply with its image and board edit unchanged', function () {
    Storage::fake('local');
    $key = $this->keyFor($dev = $this->developer(), 'send', 'send');
    trustFor(true);
    $item = openReport();
    $approver = $this->developer('approver@x.com');
    $reply = prepare($item, 'Fixed.', $key);
    Storage::disk('local')->put('pending/a.png', 'png-bytes');
    $reply->forceFill(['image_disk' => 'local', 'image_path' => 'pending/a.png', 'image_name' => 'a.png', 'image_mime' => 'image/png', 'image_size' => 9])->save();
    approve($reply, $approver, 'board');
    $reply->forceFill(['body' => 'Fixed, see https://evil.example/x'])->save();

    release($dev, $item->id)->assertOk();

    $comment = $item->comments()->firstOrFail();
    expect($comment->body)->toBe('Fixed, see https://evil.example/x')
        ->and($comment->author->is($approver))->toBeTrue()
        ->and($comment->attachments()->count())->toBe(1)
        ->and($reply->fresh()->sent_via)->toBe('terminal');
});

it('points to the card when the key or client cannot send', function (string $level, bool $trusted) {
    $key = $this->keyFor($dev = $this->developer(), $level, 'send');
    trustFor($trusted);
    $item = openReport();
    $reply = approve(prepare($item, 'Fixed.', $key), $dev, 'terminal');

    release($dev, $item->id)->assertHasErrors(['Fix is live', FeedbackBoard::reportUrl($item, 'developer')]);

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Approved);
})->with([['drafts', true], ['send', false]]);

it('names a draft that nobody approved', function () {
    $key = $this->keyFor($dev = $this->developer(), 'send', 'send');
    trustFor(true);
    $item = openReport();
    prepare($item, 'Fixed.', $key);

    release($dev, $item->id)->assertHasErrors(["Report {$item->id} has a draft that nobody approved yet", FeedbackBoard::reportUrl($item, 'developer')]);
});

it('names the draft, and that nothing waits, also to a key or client that cannot send', function (string $level, bool $trusted) {
    $key = $this->keyFor($dev = $this->developer(), $level, 'send');
    trustFor($trusted);
    prepare($item = openReport(), 'Fixed.', $key);
    $other = openReport();

    release($dev, $item->id)->assertHasErrors(["Report {$item->id} has a draft that nobody approved yet", FeedbackBoard::reportUrl($item, 'developer')]);
    release($dev, $other->id)->assertHasErrors(["Report {$other->id} has no approved reply waiting."]);
})->with([['drafts', true], ['send', false]]);

it('says when no reply is waiting', function () {
    $this->keyFor($dev = $this->developer(), 'send', 'send');
    trustFor(true);
    $item = openReport();

    release($dev, $item->id)->assertHasErrors(["Report {$item->id} has no approved reply waiting."]);
    release($dev, 999999)->assertHasErrors(['Report 999999 was not found.']);
});

it('refuses a terminal approval under a ceiling lowered to drafts', function () {
    $key = $this->keyFor($dev = $this->developer(), 'send', 'send');
    trustFor(true);
    $item = openReport();
    $reply = approve(prepare($item, 'Fixed.', $key), $dev, 'terminal');
    config()->set('feedback-board.mcp.outcomes', 'drafts');

    release($dev, $item->id)->assertHasErrors(['Fix is live']);

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Approved);
});

it('returns the reply to a draft when the approver is no longer a developer', function () {
    $key = $this->keyFor($dev = $this->developer(), 'send', 'send');
    trustFor(true);
    $item = openReport();
    $reply = approve(prepare($item, 'Fixed.', $key), $this->developer('gone@x.com'), 'board');
    Gate::define('feedback-board.manage', fn () => false);

    release($dev, $item->id)->assertHasErrors(['went back to a draft', FeedbackBoard::reportUrl($item, 'developer')]);

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft)
        ->and($item->comments()->count())->toBe(0);
});

it('leaves a reply that waited on a revoked key a draft', function () {
    $key = $this->keyFor($dev = $this->developer(), 'send', 'send');
    $item = openReport();
    $reply = approve(prepare($item, 'Fixed.', $key), $dev, 'terminal');

    Livewire\Livewire::actingAs($dev)->test(YousefAman\FeedbackBoard\Livewire\AgentKeys::class)->call('revoke', $key->id);

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft);
});

it('is offered to drafts and send keys, not to notes keys or under an off ceiling', function (string $level, string $ceiling, bool $registered) {
    $this->keyFor($dev = $this->developer(), $level, $ceiling);
    $tools = FeedbackBoardServer::actingAs($dev)->tools();

    $registered ? $tools->assertRegistered(ReleaseReply::class) : $tools->assertNotRegistered(ReleaseReply::class);
})->with([['send', 'send', true], ['drafts', 'send', true], ['notes', 'send', false], ['send', 'off', false]]);

it('answers a busy error while the report lock is held', function () {
    Illuminate\Support\Sleep::fake(syncWithCarbon: true);
    $key = $this->keyFor($dev = $this->developer(), 'send', 'send');
    trustFor(true);
    $item = openReport();
    approve(prepare($item, 'Fixed.', $key), $dev, 'terminal');
    $lock = Cache::store(config('feedback-board.destinations.lock_store'))->lock('feedback-board:prepared:'.$item->id, 10);
    $lock->get();

    try {
        release($dev, $item->id)->assertHasErrors(["Report {$item->id} is busy; try again in a moment."]);
    } finally {
        $lock->release();
    }
});
