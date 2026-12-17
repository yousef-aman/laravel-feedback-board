<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\{Exceptions, Route, Schema};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackAgentKey;
use YousefAman\FeedbackBoard\Tests\Mcp\Fixtures\Outsider;

function mcpCall(#[\SensitiveParameter] string $header)
{
    $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => (object) []];
    $headers = [
        'Accept' => 'application/json, text/event-stream',
        'MCP-Method' => 'tools/list',
    ];

    if ($header !== '') {
        $headers['Authorization'] = $header;
    }

    return test()->postJson(route('feedback-board.mcp'), $body, $headers);
}

function mcpPost(#[\SensitiveParameter] string $plain)
{
    return mcpCall('Bearer '.$plain);
}

it("answers a developer's key", function () {
    ['key' => $key, 'plain' => $plain] = FeedbackAgentKey::issue($this->developer(), 'laptop');

    $response = mcpPost($plain);

    $response->assertOk();
    expect($response->json('result.tools'))->toBeArray()
        ->and($key->fresh()->last_used_at)->not->toBeNull();
});

it('answers the same 401 to every bad key', function (Closure $setup) {
    $header = $setup->call($this);

    mcpCall($header)->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);
})->with([
    'no header' => [fn () => ''],
    'a wrong key' => [fn () => 'Bearer fbk_'.str_repeat('a', 48)],
    'a revoked key' => [function () {
        ['key' => $key, 'plain' => $plain] = FeedbackAgentKey::issue($this->developer(), 'laptop');
        $key->delete();

        return 'Bearer '.$plain;
    }],
    'an owner removed from developers' => [function () {
        ['plain' => $plain] = FeedbackAgentKey::issue($this->developer(), 'laptop');
        FeedbackBoard::resolveDevelopersUsing(fn () => false);

        return 'Bearer '.$plain;
    }],
    'a deleted owner' => [function () {
        $owner = $this->developer();
        ['plain' => $plain] = FeedbackAgentKey::issue($owner, 'laptop');
        $owner->delete();

        return 'Bearer '.$plain;
    }],
    'an owner of no developer guard' => [function () {
        Schema::create('outsiders', fn ($table) => $table->id());
        $this->developer();
        $outsider = Outsider::create([]);
        ['plain' => $plain] = FeedbackAgentKey::issue($outsider, 'laptop');

        return 'Bearer '.$plain;
    }],
]);

it('accepts the scheme in any case and a key with spaces around it', function () {
    ['plain' => $plain] = FeedbackAgentKey::issue($this->developer(), 'laptop');

    mcpCall("bearer  {$plain} ")->assertOk();
});

it('limits each key to the configured requests a minute', function () {
    config(['feedback-board.mcp.rate_limit' => 2]);
    $owner = $this->developer();
    ['plain' => $first] = FeedbackAgentKey::issue($owner, 'one');
    ['plain' => $second] = FeedbackAgentKey::issue($owner, 'two');

    mcpPost($first)->assertOk();
    mcpPost($first)->assertOk();
    mcpPost($first)->assertStatus(429);
    mcpPost($second)->assertOk();
});

it('sets no cookie and starts no session', function () {
    ['plain' => $plain] = FeedbackAgentKey::issue($this->developer(), 'laptop');

    $response = mcpPost($plain)->assertOk();
    $middleware = Route::getRoutes()->getByName('feedback-board.mcp')->gatherMiddleware();

    expect($response->headers->has('Set-Cookie'))->toBeFalse()
        ->and($middleware)->not->toContain('web')
        ->and(array_intersect($middleware, (array) config('feedback-board.route_middleware')))->toBe([]);
});

it('reports an error while checking a key and still answers 401', function () {
    Exceptions::fake();
    $owner = $this->developer();
    ['key' => $key, 'plain' => $plain] = FeedbackAgentKey::issue($owner, 'laptop');
    $key->forceFill(['owner_type' => 'App\\Missing\\Owner'])->save();

    mcpPost($plain)->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);

    Exceptions::assertReportedCount(1);
});

it('keeps the key out of the trace of an exception reported during the check', function () {
    ['plain' => $plain] = FeedbackAgentKey::issue($this->developer(), 'laptop');
    Schema::drop('feedback_agent_keys');
    Exceptions::fake();

    $previous = ini_set('zend.exception_ignore_args', '0');

    try {
        mcpPost($plain)->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }

    Exceptions::assertReported(function (QueryException $e) use ($plain) {
        for ($seen = $e; $seen !== null; $seen = $seen->getPrevious()) {
            if (str_contains(json_encode(array_map(fn ($frame) => array_map(fn ($arg) => is_scalar($arg) ? $arg : null, $frame['args'] ?? []), $seen->getTrace())), $plain)) {
                return false;
            }
        }

        return true;
    });
});

it('checks the key before the protocol: a GET is 401 without a key and 405 with one', function () {
    $this->getJson(route('feedback-board.mcp'))
        ->assertStatus(401)
        ->assertExactJson(['message' => 'Unauthenticated.']);

    ['plain' => $plain] = FeedbackAgentKey::issue($this->developer(), 'laptop');

    $this->getJson(route('feedback-board.mcp'), ['Authorization' => 'Bearer '.$plain])->assertStatus(405);
});
