<?php

use Illuminate\Support\Facades\{Artisan, Schema};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\{FeedbackAgentKey, FeedbackItem};
use YousefAman\FeedbackBoard\Tests\Mcp\Fixtures\Admin;
use YousefAman\FeedbackBoard\Tests\TestUser;

function adminGuard(): Admin
{
    Schema::create('admins', function ($table) {
        $table->id();
        $table->string('name');
    });
    config([
        'auth.providers.admins' => ['driver' => 'eloquent', 'model' => Admin::class],
        'auth.guards.admin' => ['driver' => 'session', 'provider' => 'admins'],
        'auth.providers.users.model' => TestUser::class,
    ]);
    FeedbackBoard::resolveDevelopersUsing(fn () => true);

    return Admin::create(['name' => 'Root']);
}

function addNoteOverHttp(string $plain, int $itemId)
{
    return test()->postJson(route('feedback-board.mcp'), [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'add_note', 'arguments' => ['id' => $itemId, 'body' => 'a note']],
    ], [
        'Accept' => 'application/json, text/event-stream',
        'MCP-Method' => 'tools/call',
        'Authorization' => 'Bearer '.$plain,
    ]);
}

it('writes a note authored by the key owner on the default guard', function () {
    $dev = $this->developer();
    $item = FeedbackItem::factory()->create();
    ['plain' => $plain] = FeedbackAgentKey::issue($dev, 'laptop');

    addNoteOverHttp($plain, $item->id)->assertOk()->assertJsonPath('result.isError', false);

    $note = $item->comments()->firstOrFail();
    expect($note->author->is($dev))->toBeTrue();
});

it('lets only the configured developer guard in', function () {
    $admin = adminGuard();
    $web = TestUser::create(['name' => 'Web', 'email' => 'w@x.com']);
    config(['feedback-board.auth.guards' => ['web', 'admin'], 'feedback-board.auth.developer_guards' => ['admin']]);
    $item = FeedbackItem::factory()->create();

    ['plain' => $adminKey] = FeedbackAgentKey::issue($admin, 'admin');
    ['plain' => $webKey] = FeedbackAgentKey::issue($web, 'web');

    addNoteOverHttp($adminKey, $item->id)->assertOk();
    expect($item->comments()->firstOrFail()->author->is($admin))->toBeTrue();

    addNoteOverHttp($webKey, $item->id)->assertStatus(401);
});

it('answers a key of a non-default guard in implicit mode', function () {
    $admin = adminGuard();
    config(['auth.defaults.guard' => 'web']);
    $item = FeedbackItem::factory()->create();
    ['plain' => $plain] = FeedbackAgentKey::issue($admin, 'admin');

    addNoteOverHttp($plain, $item->id)->assertOk()->assertJsonPath('result.isError', false);

    $note = $item->comments()->firstOrFail();
    expect($note->author->is($admin))->toBeTrue()
        ->and(FeedbackBoard::agentGuards())->toContain('web', 'admin');
});

it('creates a key for an admin with --guard in implicit and explicit mode', function (bool $explicit) {
    $admin = adminGuard();
    $explicit && config(['feedback-board.auth.guards' => ['web', 'admin'], 'feedback-board.auth.developer_guards' => ['admin']]);

    expect(Artisan::call('feedback-board:agent-key', ['user' => $admin->getKey(), '--guard' => 'admin']))->toBe(0)
        ->and(FeedbackAgentKey::query()->count())->toBe(1);
})->with([false, true]);
