<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\{Exceptions, Route, Schema};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackAgentKey;
use YousefAman\FeedbackBoard\Tests\Mcp\Fixtures\Outsider;

function mcpCall(#[\SensitiveParameter] string $header, string $method = 'tools/list')
{
    $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) []];
    $headers = [
        'Accept' => 'application/json, text/event-stream',
        'MCP-Method' => $method,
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

it('serves the skill and the prompt whatever the outcomes ceiling', function (?string $ceiling) {
    config()->set('feedback-board.mcp.outcomes', $ceiling);
    ['plain' => $plain] = FeedbackAgentKey::issue($this->developer(), 'laptop');

    $skills = mcpCall('Bearer '.$plain, 'skills/list');
    $prompts = mcpCall('Bearer '.$plain, 'prompts/list');

    expect($skills->assertOk()->json('result.skills.*.frontmatter.name'))->toContain('feedback-board-reports')
        ->and($prompts->assertOk()->json('result.prompts.*.name'))->toContain('work-reports');
})->with(['off' => ['off'], 'drafts' => ['drafts']]);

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

it('marks finish_report as needing the person and lists only the old tools with the ceiling off', function () {
    $owner = $this->developer();
    config()->set('feedback-board.mcp.outcomes', 'drafts');
    ['plain' => $plain] = FeedbackAgentKey::issue($owner, 'laptop', \YousefAman\FeedbackBoard\Enums\AgentLevel::Drafts);

    $tools = collect(mcpPost($plain)->assertOk()->json('result.tools'))->keyBy('name');

    expect($tools->keys()->all())->toContain('finish_report')
        ->and($tools['finish_report']['_meta']['anthropic/requiresUserInteraction'])->toBeTrue();
    foreach (['list_reports', 'get_report', 'get_report_images', 'add_note', 'link_pull_request'] as $name) {
        expect($tools[$name])->not->toHaveKey('_meta');
    }

    config()->set('feedback-board.mcp.outcomes', 'off');
    expect(collect(mcpPost($plain)->assertOk()->json('result.tools'))->pluck('name')->sort()->values()->all())
        ->toBe(['add_note', 'get_report', 'get_report_images', 'link_pull_request', 'list_reports']);
});

it('adds the outcome sentence to the server instructions only when the ceiling is on', function () {
    $new = 'It can also prepare the reply that ends a report (finish_report); a person approves that reply before the reporter sees it. Use the outcomes declined and closed only when the developer asked for them.';
    $instructions = fn () => app(\YousefAman\FeedbackBoard\Mcp\FeedbackBoardServer::class, ['transport' => new \Laravel\Mcp\Server\Transport\FakeTransporter])->createContext()->instructions;

    config()->set('feedback-board.mcp.outcomes', 'off');
    expect($instructions())->not->toContain('finish_report')->toContain("It cannot reply to users or change a report's status, priority or assignee");

    config()->set('feedback-board.mcp.outcomes', 'drafts');
    expect($instructions())->toContain($new)->toContain("It cannot change a report's type or assignee.")->not->toContain('It cannot reply to users');
});

function mcpToolsCall(string $plain, string $tool, array $arguments, ?array $clientInfo)
{
    $params = ['name' => $tool, 'arguments' => $arguments];

    if ($clientInfo !== null) {
        $params['_meta'] = ['io.modelcontextprotocol/clientInfo' => $clientInfo];
    }

    return test()->postJson(route('feedback-board.mcp'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => $params], [
        'Accept' => 'application/json, text/event-stream',
        'MCP-Method' => 'tools/call',
        'Authorization' => 'Bearer '.$plain,
    ]);
}

it('sends a reply from a real tools/call that names Claude Code', function () {
    config()->set('feedback-board.mcp.outcomes', 'send');
    ['plain' => $plain] = FeedbackAgentKey::issue($this->developer(), 'laptop', YousefAman\FeedbackBoard\Enums\AgentLevel::Send);
    $item = openReport();

    $response = mcpToolsCall($plain, 'finish_report', ['id' => $item->id, 'reply' => 'Done.', 'live' => true], ['name' => 'claude-code', 'title' => 'Claude Code', 'version' => '2.1.353']);

    expect($response->assertOk()->json('result.content.0.text'))->toBe("Reply sent to the reporter; report {$item->id} is resolved.")
        ->and($item->fresh()->status)->toBe(YousefAman\FeedbackBoard\Enums\FeedbackStatus::Resolved);
});

it('saves a draft from a real tools/call without the client info', function (?array $info) {
    config()->set('feedback-board.mcp.outcomes', 'send');
    ['plain' => $plain] = FeedbackAgentKey::issue($this->developer(), 'laptop', YousefAman\FeedbackBoard\Enums\AgentLevel::Send);
    $item = openReport();

    $text = mcpToolsCall($plain, 'finish_report', ['id' => $item->id, 'reply' => 'Done.', 'live' => true], $info)->assertOk()->json('result.content.0.text');

    expect($text)->toContain('Saved as a draft')
        ->and($item->fresh()->status)->toBe(YousefAman\FeedbackBoard\Enums\FeedbackStatus::New);
})->with([[null], [['name' => 'claude-code', 'version' => '2.1.352']], [['name' => 'other', 'version' => '9.0.0']]]);

it('flags release_reply for user interaction in tools/list', function () {
    config()->set('feedback-board.mcp.outcomes', 'send');
    ['plain' => $plain] = FeedbackAgentKey::issue($this->developer(), 'laptop', YousefAman\FeedbackBoard\Enums\AgentLevel::Send);

    $tools = collect(mcpPost($plain)->assertOk()->json('result.tools'))->keyBy('name');

    expect($tools['release_reply']['_meta']['anthropic/requiresUserInteraction'])->toBeTrue();
});

it('refuses a notes key that calls finish_report by name, and stores nothing', function () {
    config()->set('feedback-board.mcp.outcomes', 'send');
    ['plain' => $plain] = FeedbackAgentKey::issue($this->developer(), 'laptop', YousefAman\FeedbackBoard\Enums\AgentLevel::Notes);
    $item = openReport();

    $response = mcpToolsCall($plain, 'finish_report', ['id' => $item->id, 'reply' => 'Done.', 'live' => true], ['name' => 'claude-code', 'version' => '2.1.353']);

    $response->assertStatus(400);
    expect($response->json('result.content.0.text'))->toBeNull()
        ->and($response->json('error.message'))->toBe('Tool [finish_report] not found.')
        ->and(YousefAman\FeedbackBoard\Models\FeedbackPreparedReply::count())->toBe(0)
        ->and($item->fresh()->status)->toBe(YousefAman\FeedbackBoard\Enums\FeedbackStatus::New);
});
