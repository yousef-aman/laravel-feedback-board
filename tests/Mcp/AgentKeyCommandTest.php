<?php

use Illuminate\Support\Facades\Artisan;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Models\FeedbackAgentKey;
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(fn () => config()->set('auth.providers.users.model', TestUser::class));

it('creates a key for a developer and prints it with the Claude Code line', function () {
    $dev = $this->developer();

    expect(Artisan::call('feedback-board:agent-key', ['user' => $dev->getKey(), '--name' => 'Laptop']))->toBe(0);

    $key = FeedbackAgentKey::query()->firstOrFail();
    expect($key->name)->toBe('Laptop');

    $output = Artisan::output();
    preg_match('/fbk_[A-Za-z0-9]{48}/', $output, $match);

    expect(FeedbackAgentKey::findByPlain($match[0])?->is($key))->toBeTrue()
        ->and($output)->toContain(AgentAccess::claudeCommand(AgentAccess::url(), $match[0]));
});

it('refuses a user who is not a developer', function () {
    $user = $this->developer();
    FeedbackBoard::resolveDevelopersUsing(fn () => false);

    $this->artisan('feedback-board:agent-key', ['user' => $user->getKey()])
        ->expectsOutputToContain("User {$user->getKey()} is not a developer.")
        ->assertExitCode(1);

    expect(FeedbackAgentKey::query()->count())->toBe(0);
});

it('refuses an unknown user', function () {
    $this->developer();

    $this->artisan('feedback-board:agent-key', ['user' => 999])
        ->expectsOutputToContain('User 999 was not found.')
        ->assertExitCode(1);
});

it('refuses a guard that is not a developer guard', function () {
    $dev = $this->developer();

    $this->artisan('feedback-board:agent-key', ['user' => $dev->getKey(), '--guard' => 'nope'])
        ->expectsOutputToContain('The guard "nope" is not a developer guard.')
        ->assertExitCode(1);
});

it('stops at ten keys', function () {
    $dev = $this->developer();
    foreach (range(1, 10) as $i) {
        FeedbackAgentKey::issue($dev, "k{$i}");
    }

    $this->artisan('feedback-board:agent-key', ['user' => $dev->getKey()])
        ->expectsOutputToContain("User {$dev->getKey()} has 10 keys. Revoke one on the board first.")
        ->assertExitCode(1);
});

it('refuses an empty name and one over 60 characters', function (string $name) {
    $dev = $this->developer();

    $this->artisan('feedback-board:agent-key', ['user' => $dev->getKey(), '--name' => $name])
        ->expectsOutputToContain('The name is required and at most 60 characters.')
        ->assertExitCode(1);

    expect(FeedbackAgentKey::query()->count())->toBe(0);
})->with(['empty' => '', 'too long' => str_repeat('a', 61)]);

it('stores the level asked for, up to the ceiling', function () {
    config()->set('feedback-board.mcp.outcomes', 'drafts');
    $dev = $this->developer();

    expect(Artisan::call('feedback-board:agent-key', ['user' => $dev->getKey(), '--level' => 'drafts']))->toBe(0)
        ->and(FeedbackAgentKey::query()->firstOrFail()->agentLevel()->value)->toBe('drafts');
});

it('stores notes when no level is given', function () {
    $dev = $this->developer();
    Artisan::call('feedback-board:agent-key', ['user' => $dev->getKey()]);

    expect(FeedbackAgentKey::query()->firstOrFail()->agentLevel()->value)->toBe('notes');
});

it('refuses a level above the ceiling', function () {
    config()->set('feedback-board.mcp.outcomes', 'drafts');
    $dev = $this->developer();

    $this->artisan('feedback-board:agent-key', ['user' => $dev->getKey(), '--level' => 'send'])
        ->expectsOutputToContain('ceiling (drafts)')
        ->assertExitCode(1);

    expect(FeedbackAgentKey::query()->count())->toBe(0);
});

it('refuses a level above an off ceiling', function () {
    $dev = $this->developer();

    $this->artisan('feedback-board:agent-key', ['user' => $dev->getKey(), '--level' => 'drafts'])->assertExitCode(1);
});

it('refuses an unknown level', function () {
    $dev = $this->developer();

    $this->artisan('feedback-board:agent-key', ['user' => $dev->getKey(), '--level' => 'x'])
        ->expectsOutputToContain('The level must be notes, drafts or send.')
        ->assertExitCode(1);
});

it('stores the send level under a send ceiling', function () {
    config()->set('feedback-board.mcp.outcomes', 'send');
    $dev = $this->developer();

    $this->artisan('feedback-board:agent-key', ['user' => $dev->getKey(), '--level' => 'send'])->assertExitCode(0);

    expect(FeedbackAgentKey::query()->firstOrFail()->agentLevel()->value)->toBe('send');
});
