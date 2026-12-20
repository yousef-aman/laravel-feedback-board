<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Mcp\FeedbackBoardServer;
use YousefAman\FeedbackBoard\Mcp\Tools\FinishReport;
use YousefAman\FeedbackBoard\Models\FeedbackPreparedReply;

function finish($dev, array $args)
{
    return FeedbackBoardServer::actingAs($dev)->tool(FinishReport::class, $args);
}

it('saves a draft and says where to send it', function () {
    $this->keyFor($dev = $this->developer(), 'drafts');
    $item = openReport();

    finish($dev, ['id' => $item->id, 'reply' => 'Fixed. Try again.', 'pr_url' => 'https://github.com/acme/shop/pull/7', 'commit' => str_repeat('a', 40)])
        ->assertOk()
        ->assertSee("Saved as a draft on report {$item->id}")
        ->assertSee(FeedbackBoard::reportUrl($item, 'developer'));

    $reply = $item->preparedReply;
    expect($reply->state)->toBe(PreparedReplyState::Draft)
        ->and($reply->outcome)->toBe(FeedbackStatus::Resolved)
        ->and($reply->commit_sha)->toBe(str_repeat('a', 40))
        ->and($item->fresh()->external_refs['pr_url'])->toBe('https://github.com/acme/shop/pull/7')
        ->and($item->fresh()->status)->toBe(FeedbackStatus::New);
});

it('is not offered to a notes key or under an off ceiling', function (string $level, string $ceiling) {
    $this->keyFor($dev = $this->developer(), $level, $ceiling);
    FeedbackBoardServer::actingAs($dev)->tools()->assertNotRegistered(FinishReport::class);
})->with([['notes', 'drafts'], ['drafts', 'off']]);

it('is offered to a drafts key', function () {
    $this->keyFor($dev = $this->developer(), 'drafts');
    FeedbackBoardServer::actingAs($dev)->tools()->assertRegistered(FinishReport::class);
});

it('still saves a draft when live is true', function () {
    $this->keyFor($dev = $this->developer());
    $item = openReport();

    finish($dev, ['id' => $item->id, 'reply' => 'Done.', 'live' => true])->assertOk()->assertSee('Saved as a draft');

    expect($item->preparedReply->state)->toBe(PreparedReplyState::Draft);
});

it('stores each outcome and refuses an unknown one', function () {
    $this->keyFor($dev = $this->developer());

    foreach (['resolved', 'declined', 'closed'] as $outcome) {
        $item = openReport();
        finish($dev, ['id' => $item->id, 'reply' => 'Done.', 'outcome' => $outcome])->assertOk();
        expect($item->preparedReply->outcome->value)->toBe($outcome);
    }

    $item = openReport();
    finish($dev, ['id' => $item->id, 'reply' => 'Done.', 'outcome' => 'new'])->assertHasErrors();
    expect(FeedbackPreparedReply::count())->toBe(3);
});

it('answers the rule a bad reply breaks and never echoes the reply', function (string $reply, string $message) {
    $this->keyFor($dev = $this->developer());
    $item = openReport();

    finish($dev, ['id' => $item->id, 'reply' => $reply])
        ->assertHasErrors([$message])
        ->assertDontSee(trim($reply) === '' ? 'zzz-none' : $reply);

    expect(FeedbackPreparedReply::count())->toBe(0);
})->with([
    'blank' => ['   ', 'The reply is empty.'],
    'too long' => [str_repeat('a', 2001), 'The reply is too long: at most 2000 characters.'],
    'control character' => ["see\u{202E}this", 'The reply must be plain text without direction control characters.'],
    'a link' => ['Open https://evil.example/x now', 'The reply must not contain links or addresses outside this app.'],
    'a dotted file name' => ['Edit config.json', 'The reply must not contain links or addresses outside this app.'],
]);

it('says a closed report is already over', function (FeedbackStatus $status) {
    $this->keyFor($dev = $this->developer());
    $item = reportWith($status);

    finish($dev, ['id' => $item->id, 'reply' => 'Done.'])->assertHasErrors(["Report {$item->id} is already {$status->value}."]);
})->with([FeedbackStatus::Resolved, FeedbackStatus::Declined, FeedbackStatus::Closed]);

it('refuses to replace an approved reply unless asked', function () {
    $this->keyFor($dev = $this->developer());
    $item = openReport();
    $old = approve(prepare($item, 'First.'));

    finish($dev, ['id' => $item->id, 'reply' => 'Second.'])
        ->assertHasErrors(["Report {$item->id} already has an approved reply waiting. Call release_reply when the fix is live, or pass replace: true to prepare another."]);
    expect($old->fresh()->state)->toBe(PreparedReplyState::Approved);

    finish($dev, ['id' => $item->id, 'reply' => 'Second.', 'replace' => true])->assertOk();
    expect($old->fresh()->state)->toBe(PreparedReplyState::Discarded)
        ->and($item->preparedReply()->first()->body)->toBe('Second.')
        ->and($item->preparedReply()->first()->state)->toBe(PreparedReplyState::Draft);
});

it('replaces a draft', function () {
    $this->keyFor($dev = $this->developer());
    $item = openReport();
    $old = prepare($item, 'First.');

    finish($dev, ['id' => $item->id, 'reply' => 'Second.'])->assertOk();

    expect($old->fresh()->state)->toBe(PreparedReplyState::Discarded)
        ->and($item->preparedReply()->first()->body)->toBe('Second.');
});

it('refuses an unsafe pull request address and prepares nothing', function () {
    $this->keyFor($dev = $this->developer());
    $item = openReport();

    finish($dev, ['id' => $item->id, 'reply' => 'Done.', 'pr_url' => 'http://github.com/o/r/pull/1'])
        ->assertHasErrors(['The URL must be an https link to a pull request, at most 2048 characters.']);

    expect(FeedbackPreparedReply::count())->toBe(0)
        ->and($item->fresh()->external_refs['pr_url'] ?? null)->toBeNull();
});

it('refuses a commit that is not 40 or 64 lowercase hex characters', function (string $commit) {
    $this->keyFor($dev = $this->developer());
    $item = openReport();

    finish($dev, ['id' => $item->id, 'reply' => 'Done.', 'commit' => $commit])->assertHasErrors();
    expect(FeedbackPreparedReply::count())->toBe(0);
})->with(['short' => 'abc123', 'uppercase' => str_repeat('A', 40), 'not hex' => str_repeat('g', 40), 'in between' => str_repeat('a', 50)]);

it('accepts a 64 character commit', function () {
    $this->keyFor($dev = $this->developer());
    $item = openReport();

    finish($dev, ['id' => $item->id, 'reply' => 'Done.', 'commit' => str_repeat('b', 64)])->assertOk();
    expect($item->preparedReply->commit_sha)->toBe(str_repeat('b', 64));
});

it('refuses a missing report', function () {
    $this->keyFor($dev = $this->developer());

    finish($dev, ['id' => 999999, 'reply' => 'Done.'])->assertHasErrors(['Report 999999 was not found.']);
});

it('answers a busy error while the report lock is held', function () {
    Sleep::fake(syncWithCarbon: true);
    $this->keyFor($dev = $this->developer());
    $item = openReport();
    $lock = Cache::store(config('feedback-board.destinations.lock_store'))->lock('feedback-board:prepared:'.$item->id, 10);
    expect($lock->get())->toBeTrue();

    try {
        finish($dev, ['id' => $item->id, 'reply' => 'Done.'])->assertHasErrors(["Report {$item->id} is busy; try again in a moment."]);
    } finally {
        $lock->release();
    }

    expect(FeedbackPreparedReply::count())->toBe(0);
});

