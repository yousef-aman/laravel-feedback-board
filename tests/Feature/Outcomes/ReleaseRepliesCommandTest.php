<?php

use Illuminate\Support\Facades\{Http, Notification, Process};
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackPreparedReply;
use YousefAman\FeedbackBoard\Support\ExternalRefs;

const A40 = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const B40 = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

function gitSays(int $a = 0, int $b = 1): void
{
    Process::fake([
        '*'.A40.'*' => Process::result(exitCode: $a),
        '*'.B40.'*' => Process::result(exitCode: $b),
    ]);
}

beforeEach(function () {
    Notification::fake();
    Http::preventStrayRequests();
    Process::preventStrayProcesses();
    config()->set('feedback-board.destinations.github.token', null);
    onCeiling('drafts');
});

it('sends approved replies whose fix is live and leaves the rest', function () {
    $live = approve(prepare(openReport(), 'Fixed A.', commit: A40), via: 'board');
    $notYet = approve(prepare(openReport(), 'Fixed B.', commit: B40), via: 'board');
    $draft = prepare(openReport(), 'Fixed C.', commit: A40);
    gitSays();

    $this->artisan('feedback-board:release-replies')
        ->expectsOutputToContain('Report '.$live->feedback_item_id.': sent')
        ->expectsOutputToContain('Report '.$notYet->feedback_item_id.': not live yet')
        ->assertExitCode(0);

    expect($live->fresh()->state)->toBe(PreparedReplyState::Sent)->and($live->fresh()->sent_via)->toBe('command')
        ->and($notYet->fresh()->state)->toBe(PreparedReplyState::Approved)
        ->and($draft->fresh()->state)->toBe(PreparedReplyState::Draft);
});

it('says why it cannot tell and keeps the reply waiting', function () {
    $reply = approve(prepare(openReport(), 'Fixed.'));

    $this->artisan('feedback-board:release-replies')
        ->expectsOutputToContain('Report '.$reply->feedback_item_id.': cannot tell')
        ->assertExitCode(0);

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Approved);
});

it('sends nothing on a dry run and prints the live line', function () {
    $live = approve(prepare(openReport(), 'Fixed A.', commit: A40));
    gitSays();

    $this->artisan('feedback-board:release-replies --dry-run')
        ->expectsOutputToContain('Report '.$live->feedback_item_id.': live, would send')
        ->assertExitCode(0);

    expect($live->fresh()->state)->toBe(PreparedReplyState::Approved);
});

it('uses the PR and --branch from the command line', function () {
    config()->set('feedback-board.destinations.github.token', 'secret-token');
    $item = openReport();
    ExternalRefs::put($item->id, 'pr_url', 'https://github.com/acme/app/pull/7');
    $reply = approve(prepare($item, 'Fixed.'));
    Http::fake(['api.github.com/*' => Http::response([
        'merged' => true, 'merge_commit_sha' => B40,
        'base' => ['ref' => 'develop', 'repo' => ['default_branch' => 'main']],
    ])]);
    Process::fake(['*' => Process::result(exitCode: 0)]);

    $this->artisan('feedback-board:release-replies')->expectsOutputToContain('not live yet')->assertExitCode(0);
    expect($reply->fresh()->state)->toBe(PreparedReplyState::Approved);

    $this->artisan('feedback-board:release-replies --branch=develop')->expectsOutputToContain('sent')->assertExitCode(0);
    expect($reply->fresh()->state)->toBe(PreparedReplyState::Sent);
});

it('sends ids without the live check and refuses a draft', function () {
    $waiting = approve(prepare(openReport(), 'Fixed A.', commit: B40));
    $draft = prepare(openReport(), 'Fixed B.');
    gitSays();

    $this->artisan('feedback-board:release-replies', ['ids' => [$waiting->feedback_item_id, $draft->feedback_item_id]])
        ->expectsOutputToContain('Report '.$waiting->feedback_item_id.': sent')
        ->expectsOutputToContain('Report '.$draft->feedback_item_id.': the reply is a draft')
        ->assertExitCode(0);

    expect($waiting->fresh()->state)->toBe(PreparedReplyState::Sent)->and($draft->fresh()->state)->toBe(PreparedReplyState::Draft);
    Process::assertNothingRan();
});

it('gives a line for an unknown id and an id with no waiting reply', function () {
    $plain = openReport();

    $this->artisan('feedback-board:release-replies', ['ids' => ['999999', (string) $plain->id, 'abc']])
        ->expectsOutputToContain('Report 999999: not found')
        ->expectsOutputToContain('Report '.$plain->id.': no prepared reply is waiting')
        ->expectsOutputToContain('Report abc: not found')
        ->assertExitCode(0);
});

it('sends nothing and says so when outcomes are off', function () {
    $reply = approve(prepare(openReport(), 'Fixed.', commit: A40));
    gitSays();
    onCeiling('off');

    $this->artisan('feedback-board:release-replies')->expectsOutputToContain('off')->assertExitCode(0);
    $this->artisan('feedback-board:release-replies', ['ids' => [$reply->feedback_item_id]])->expectsOutputToContain('off')->assertExitCode(0);

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Approved);
});

it('leaves a terminal approval waiting under drafts, by sweep and by id, but sends a board one', function () {
    $terminal = approve(prepare(openReport(), 'Fixed A.', commit: A40), via: 'terminal');
    $board = approve(prepare(openReport(), 'Fixed B.', commit: A40), via: 'board');
    gitSays();

    $this->artisan('feedback-board:release-replies')->assertExitCode(0);
    expect($terminal->fresh()->state)->toBe(PreparedReplyState::Approved)->and($board->fresh()->state)->toBe(PreparedReplyState::Sent);

    $this->artisan('feedback-board:release-replies', ['ids' => [$terminal->feedback_item_id]])
        ->expectsOutputToContain('Report '.$terminal->feedback_item_id.': waiting, a terminal approval')
        ->assertExitCode(0);
    expect($terminal->fresh()->state)->toBe(PreparedReplyState::Approved);
});

it('puts the reply back to draft when the approver is no longer a developer', function () {
    $reply = approve(prepare(openReport(), 'Fixed.', commit: A40));
    gitSays();
    FeedbackBoard::resolveDevelopersUsing(fn ($user) => false);

    $this->artisan('feedback-board:release-replies')
        ->expectsOutputToContain('Report '.$reply->feedback_item_id.': the approver is no longer a developer')
        ->assertExitCode(0);

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft);
});

it('never considers declined or closed outcomes', function (FeedbackStatus $outcome) {
    $reply = approve(prepare(openReport(), 'Not doing this.', outcome: $outcome, commit: A40));
    gitSays();

    $this->artisan('feedback-board:release-replies')->doesntExpectOutputToContain('Report '.$reply->feedback_item_id)->assertExitCode(0);

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Approved);
})->with([FeedbackStatus::Declined, FeedbackStatus::Closed]);

it('prints a line when the action reports not_active and goes on', function () {
    $first = approve(prepare(openReport(), 'Fixed.', commit: A40));
    $second = approve(prepare(openReport(), 'Fixed 2.', commit: A40));
    gitSays();
    $real = app(\YousefAman\FeedbackBoard\Actions\SendOutcomeReply::class);
    $fake = Mockery::mock($real)->makePartial();
    $fake->shouldReceive('handle')->once()->withArgs(fn ($r) => $r->id === $first->id)->andThrow(\YousefAman\FeedbackBoard\Support\OutcomeReplyProblem::notActive());
    $fake->shouldReceive('handle')->once()->withArgs(fn ($r) => $r->id === $second->id)->andReturnUsing(fn (...$a) => $real->handle(...$a));
    app()->instance(\YousefAman\FeedbackBoard\Actions\SendOutcomeReply::class, $fake);

    $this->artisan('feedback-board:release-replies')
        ->expectsOutputToContain('Report '.$first->feedback_item_id.': already sent or discarded')
        ->expectsOutputToContain('Report '.$second->feedback_item_id.': sent')
        ->assertExitCode(0);
});

it('prints a line for another failure and goes on, without the exception message', function () {
    $first = approve(prepare(openReport(), 'Fixed.', commit: A40));
    $second = approve(prepare(openReport(), 'Fixed 2.', commit: A40));
    gitSays();
    $real = app(\YousefAman\FeedbackBoard\Actions\SendOutcomeReply::class);
    $fake = Mockery::mock($real)->makePartial();
    $fake->shouldReceive('handle')->once()->withArgs(fn ($r) => $r->id === $first->id)->andThrow(new RuntimeException('secret-token leaked'));
    $fake->shouldReceive('handle')->once()->withArgs(fn ($r) => $r->id === $second->id)->andReturnUsing(fn (...$a) => $real->handle(...$a));
    app()->instance(\YousefAman\FeedbackBoard\Actions\SendOutcomeReply::class, $fake);

    $this->artisan('feedback-board:release-replies')
        ->expectsOutputToContain('Report '.$first->feedback_item_id.': failed to send')
        ->doesntExpectOutputToContain('secret-token')
        ->expectsOutputToContain('Report '.$second->feedback_item_id.': sent')
        ->assertExitCode(0);
});

it('exits non-zero when the table cannot be read', function () {
    \Illuminate\Support\Facades\Schema::drop('feedback_prepared_replies');

    $this->artisan('feedback-board:release-replies')->assertExitCode(1);
});

it('never prints the token', function () {
    config()->set('feedback-board.destinations.github.token', 'secret-token');
    $item = openReport();
    ExternalRefs::put($item->id, 'pr_url', 'https://github.com/acme/app/pull/7');
    approve(prepare($item, 'Fixed.'));
    Http::fake(['api.github.com/*' => Http::response([], 403)]);

    $this->artisan('feedback-board:release-replies')->doesntExpectOutputToContain('secret-token')->assertExitCode(0);
});

it('never fetches a look-alike pull request host', function (string $url) {
    config()->set('feedback-board.destinations.github.token', 'secret-token');
    $item = openReport();
    ExternalRefs::put($item->id, 'pr_url', $url);
    approve(prepare($item, 'Fixed.'));

    $this->artisan('feedback-board:release-replies')->expectsOutputToContain('cannot tell')->assertExitCode(0);
    Http::assertNothingSent();
})->with(['https://github.com.evil.test/acme/app/pull/7', 'https://evil.test/github.com/acme/app/pull/7']);

it('never runs git for a malformed stored sha', function () {
    $reply = approve(prepare(openReport(), 'Fixed.', commit: '--upload-pack=evil'));

    $this->artisan('feedback-board:release-replies')->expectsOutputToContain('cannot tell')->assertExitCode(0);
    Process::assertNothingRan();
    expect($reply->fresh()->state)->toBe(PreparedReplyState::Approved);
});
