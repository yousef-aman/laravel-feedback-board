<?php

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\{Auth, Cache, Event, Gate, Route};
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Api\ReportPin;
use YousefAman\FeedbackBoard\Enums\{AgentLevel, PreparedReplyState};
use YousefAman\FeedbackBoard\Models\FeedbackAgentKey;
use YousefAman\FeedbackBoard\Tests\TestUser;

dataset('key endpoints', [
    'the list' => ['GET', 'agent-keys.index', []],
    'a new key' => ['POST', 'agent-keys.store', ['name' => 'laptop', 'level' => 'notes']],
    'revoking' => ['POST', 'agent-keys.revoke', []],
]);

function callKeyEndpoint(string $method, string $name, array $body, int $key, array $query = []): TestResponse
{
    return test()->json($method, route('feedback-board.api.v1.'.$name, $name === 'agent-keys.revoke' ? ['id' => $key, ...$query] : $query), $body);
}

beforeEach(function () {
    onCeiling('drafts');
    config()->set('app.name', 'Shop');
    config()->set('auth.providers.users.model', TestUser::class);
    // Registered at boot when the setting is on, which is too late here.
    Route::post('feedback-board/mcp', fn () => null)->name('feedback-board.mcp');
    Route::getRoutes()->refreshNameLookups();

    $this->travelTo('2026-10-31 12:00:00');
    $this->dev = TestUser::create(['name' => 'Dana', 'email' => 'dana@x.com']);
    $this->key = FeedbackAgentKey::issue($this->dev, 'desktop', AgentLevel::Drafts)['key'];
});

it('answers a guest with 401, and a reporter with 403', function (string $method, string $name, array $body) {
    callKeyEndpoint($method, $name, $body, $this->key->id)->assertUnauthorized();

    $this->actingAs(TestUser::create(['name' => 'Rania', 'email' => 'reporter@x.com']));
    callKeyEndpoint($method, $name, $body, $this->key->id)->assertForbidden();

    expect(FeedbackAgentKey::pluck('id')->all())->toBe([$this->key->id]);
})->with('key endpoints');

it('asks the gate, so a host that denies a developer there denies them here', function (string $method, string $name, array $body) {
    Gate::before(fn () => false);
    $this->actingAs($this->dev);

    callKeyEndpoint($method, $name, $body, $this->key->id)->assertForbidden();

    expect(FeedbackAgentKey::pluck('id')->all())->toBe([$this->key->id]);
})->with('key endpoints');

it('answers 404 where agents cannot connect', function (string $method, string $name, array $body) {
    config()->set('feedback-board.mcp.enabled', false);
    $this->actingAs($this->dev);

    callKeyEndpoint($method, $name, $body, $this->key->id)->assertNotFound();

    expect(FeedbackAgentKey::pluck('id')->all())->toBe([$this->key->id]);
})->with('key endpoints');

it('refuses a developer whose key no guard could take', function (string $method, string $name, array $body) {
    config()->set('auth.providers.users.model', YousefAman\FeedbackBoard\Models\FeedbackItem::class);
    $this->actingAs($this->dev);

    callKeyEndpoint($method, $name, $body, $this->key->id)->assertForbidden();
})->with('key endpoints');

it('works for the pinned guard\'s developer while a reporter is signed in on the first guard', function (string $method, string $name, array $body) {
    config()->set('auth.guards.staff', ['driver' => 'session', 'provider' => 'users']);
    config()->set('feedback-board.auth.guards', ['web', 'staff']);
    config()->set('feedback-board.auth.developer_guards', ['staff']);
    Auth::guard('web')->setUser(TestUser::create(['name' => 'Rania', 'email' => 'reporter@x.com']));
    Auth::guard('staff')->setUser($this->dev);

    callKeyEndpoint($method, $name, $body, $this->key->id)->assertForbidden();

    Auth::shouldUse('web'); // a new request starts on the default guard
    callKeyEndpoint($method, $name, $body, $this->key->id, ReportPin::query('staff', 'en'))->assertSuccessful();
    expect(FeedbackAgentKey::where('owner_id', '!=', $this->dev->id)->count())->toBe(0);
})->with('key endpoints');

it('lists the developer\'s own keys, newest first', function () {
    $this->travel(1)->hours();
    $new = FeedbackAgentKey::issue($this->dev, 'laptop')['key'];
    $new->touchUsed();
    FeedbackAgentKey::issue(outcomeDeveloper(), 'not mine');

    $this->actingAs($this->dev)->getJson(route('feedback-board.api.v1.agent-keys.index'))->assertOk()->assertExactJson(['data' => [
        ['id' => $new->id, 'name' => 'laptop', 'level' => 'notes', 'created_at' => '2026-10-31T13:00:00+00:00', 'last_used_at' => '2026-10-31T13:00:00+00:00'],
        ['id' => $this->key->id, 'name' => 'desktop', 'level' => 'drafts', 'created_at' => '2026-10-31T12:00:00+00:00', 'last_used_at' => null],
    ]]);
});

it('creates a key and gives its text once, in the answer and nowhere else', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged) {
        $logged[] = $message;
    });

    $response = $this->actingAs($this->dev)->postJson(route('feedback-board.api.v1.agent-keys.store'), ['name' => 'laptop', 'level' => 'drafts'])
        ->assertCreated()
        ->assertHeader('Cache-Control', 'no-store, private');

    $data = $response->json('data');
    $key = FeedbackAgentKey::findByPlain($data['plain']);
    $url = route('feedback-board.mcp');
    expect($key?->owner->is($this->dev))->toBeTrue()
        ->and($data)->toBe([
            'key' => ['id' => $key->id, 'name' => 'laptop', 'level' => 'drafts', 'created_at' => '2026-10-31T12:00:00+00:00', 'last_used_at' => null],
            'plain' => $data['plain'],
            'command' => "claude mcp add --transport http feedback-shop {$url} --header \"Authorization: Bearer {$data['plain']}\"",
            'json' => json_encode(['mcpServers' => ['feedback-shop' => ['type' => 'http', 'url' => $url, 'headers' => ['Authorization' => 'Bearer '.$data['plain']]]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        ])
        ->and((string) $response->headers)->not->toContain($data['plain'])
        ->and(json_encode(session()->all()))->not->toContain($data['plain'])
        ->and($logged)->toBe([]);

    $this->getJson(route('feedback-board.api.v1.agent-keys.index'))->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertDontSee($data['plain']);
});

it('checks the name and the level', function (array $body, array $errors) {
    $this->actingAs($this->dev)->postJson(route('feedback-board.api.v1.agent-keys.store'), $body)
        ->assertUnprocessable()->assertOnlyJsonValidationErrors($errors);

    expect(FeedbackAgentKey::count())->toBe(1);
})->with([
    'nothing' => [[], ['name', 'level']],
    'a long name' => [['name' => str_repeat('a', 61), 'level' => 'notes'], ['name']],
    'a level above what the app allows' => [['name' => 'laptop', 'level' => 'send'], ['level']],
    'an unknown level' => [['name' => 'laptop', 'level' => 'admin'], ['level']],
]);

it('refuses a name that is not UTF-8', function () {
    $this->actingAs($this->dev)->post(route('feedback-board.api.v1.agent-keys.store'), ['name' => "Caf\xE9", 'level' => 'notes'], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertOnlyJsonValidationErrors(['name']);

    expect(FeedbackAgentKey::count())->toBe(1);
});

it('refuses the eleventh key', function () {
    foreach (range(2, FeedbackAgentKey::MAX_PER_OWNER) as $n) {
        FeedbackAgentKey::issue($this->dev, 'key '.$n);
    }

    $this->actingAs($this->dev)->postJson(route('feedback-board.api.v1.agent-keys.store'), ['name' => 'laptop', 'level' => 'notes'])
        ->assertConflict()
        ->assertExactJson(['message' => __('feedback-board::feedback-board.agents.limit'), 'code' => 'limit']);

    expect(FeedbackAgentKey::count())->toBe(FeedbackAgentKey::MAX_PER_OWNER);
});

it('refuses with busy while another key is being created', function () {
    Sleep::fake(syncWithCarbon: true);
    $lock = Cache::store(config('feedback-board.destinations.lock_store'))->lock('feedback-board:agent-keys:'.$this->dev->getMorphClass().':'.$this->dev->id, 10);
    expect($lock->get())->toBeTrue();

    $this->actingAs($this->dev)->postJson(route('feedback-board.api.v1.agent-keys.store'), ['name' => 'laptop', 'level' => 'notes'])
        ->assertConflict()
        ->assertExactJson(['message' => __('feedback-board::feedback-board.agents.busy'), 'code' => 'busy']);

    expect(FeedbackAgentKey::count())->toBe(1);
});

it('revokes the developer\'s own key, and returns what it approved to a draft', function () {
    $reply = prepare(openReport(), 'Fixed.', $this->key);
    $reply->forceFill(['state' => PreparedReplyState::Approved, 'approved_via' => 'terminal', 'approved_by_type' => $this->dev->getMorphClass(), 'approved_by_id' => $this->dev->id])->save();

    $this->actingAs($this->dev)->postJson(route('feedback-board.api.v1.agent-keys.revoke', $this->key->id))->assertOk()->assertExactJson(['data' => []]);

    expect(FeedbackAgentKey::count())->toBe(0)->and($reply->fresh()->state)->toBe(PreparedReplyState::Draft);
});

it('leaves another developer\'s key alone', function () {
    $this->actingAs(outcomeDeveloper())->postJson(route('feedback-board.api.v1.agent-keys.revoke', $this->key->id))->assertOk()->assertExactJson(['data' => []]);

    expect(FeedbackAgentKey::pluck('id')->all())->toBe([$this->key->id]);
});
