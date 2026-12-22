<?php

use Illuminate\Support\Facades\{Cache, Schema};
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use YousefAman\FeedbackBoard\Livewire\{AgentKeys, FeedbackKanban};
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Models\FeedbackAgentKey;
use YousefAman\FeedbackBoard\Tests\Mcp\Fixtures\Outsider;
use YousefAman\FeedbackBoard\Tests\TestUser;

it('shows the button to developers on the board', function () {
    $html = Livewire::actingAs($this->developer())->test(FeedbackKanban::class)->html();

    expect($html)->toContain(__('feedback-board::feedback-board.agents.connect'));
});

it('shows no button to a developer on no agent guard', function () {
    Schema::create('outsiders', fn ($table) => $table->id());
    $this->developer();
    $outsider = Outsider::create([]);

    Livewire::actingAs($outsider)->test(AgentKeys::class)
        ->assertDontSee(__('feedback-board::feedback-board.agents.connect'))
        ->call('open')->assertForbidden();
});

it('creates a key and shows it once', function () {
    $component = Livewire::actingAs($this->developer())->test(AgentKeys::class)
        ->call('open')
        ->set('name', 'laptop')
        ->call('create')
        ->assertHasNoErrors();

    preg_match('/fbk_[A-Za-z0-9]{48}/', $component->html(), $match);
    $plain = $match[0];
    expect(FeedbackAgentKey::count())->toBe(1);
    $component->assertSee($plain);

    expect(json_encode($component->snapshot))->not->toContain('fbk_');

    $component->call('close')->call('open');

    expect($component->get('name'))->toBe('')
        ->and($component->html())->not->toContain($plain);
});

it('does not show the key again on the next round trip', function () {
    $dev = $this->developer();
    ['key' => $other] = FeedbackAgentKey::issue($dev, 'other');

    $component = Livewire::actingAs($dev)->test(AgentKeys::class)
        ->call('open')->set('name', 'laptop')->call('create');
    preg_match('/fbk_[A-Za-z0-9]{48}/', $component->html(), $match);

    $component->call('revoke', $other->id);

    expect($component->html())->not->toContain($match[0])
        ->and(FeedbackAgentKey::count())->toBe(1);
});

it('shows the Claude Code line and the JSON with the URL and the key', function () {
    $component = Livewire::actingAs($this->developer())->test(AgentKeys::class)
        ->call('open')->set('name', 'laptop')->call('create');

    preg_match('/fbk_[A-Za-z0-9]{48}/', $component->html(), $match);
    $plain = $match[0];
    $url = AgentAccess::url();
    $name = AgentAccess::connectionName();
    $html = $component->html();

    expect($html)->toContain(e("claude mcp add --transport http {$name} {$url} --header \"Authorization: Bearer {$plain}\""));

    $json = json_encode(
        ['mcpServers' => [$name => ['type' => 'http', 'url' => $url, 'headers' => ['Authorization' => 'Bearer '.$plain]]]],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    );
    expect($html)->toContain(e($json));
});

it('lists only the developer\'s own keys', function () {
    $dev = $this->developer();
    $other = TestUser::create(['name' => 'Other', 'email' => 'o@x.com']);
    FeedbackAgentKey::issue($dev, 'my laptop');
    FeedbackAgentKey::issue($other, 'their laptop');

    Livewire::actingAs($dev)->test(AgentKeys::class)->call('open')
        ->assertSee('my laptop')
        ->assertDontSee('their laptop')
        ->assertSee(__('feedback-board::feedback-board.agents.never_used'));
});

it('revokes an own key and ignores another\'s id', function () {
    $dev = $this->developer();
    $other = TestUser::create(['name' => 'Other', 'email' => 'o@x.com']);
    ['key' => $mine] = FeedbackAgentKey::issue($dev, 'mine');
    ['key' => $theirs] = FeedbackAgentKey::issue($other, 'theirs');

    $component = Livewire::actingAs($dev)->test(AgentKeys::class)->call('open');

    $component->call('revoke', $theirs->id);
    expect(FeedbackAgentKey::whereKey($theirs->id)->exists())->toBeTrue();

    $component->call('revoke', $mine->id);
    expect(FeedbackAgentKey::whereKey($mine->id)->exists())->toBeFalse();
});

it('refuses the eleventh key with the limit message', function () {
    $dev = $this->developer();
    foreach (range(1, 10) as $i) {
        FeedbackAgentKey::issue($dev, "key {$i}");
    }

    Livewire::actingAs($dev)->test(AgentKeys::class)->call('open')
        ->set('name', 'one more')->call('create')
        ->assertHasErrors(['name'])
        ->assertSee(__('feedback-board::feedback-board.agents.limit'))
        ->assertDontSee('fbk_');
    expect(FeedbackAgentKey::count())->toBe(10);
});

it('validates the key name', function () {
    Livewire::actingAs($this->developer())->test(AgentKeys::class)->call('open')
        ->set('name', '')->call('create')->assertHasErrors(['name' => 'required'])
        ->set('name', str_repeat('a', 61))->call('create')->assertHasErrors(['name' => 'max']);
});

it('forbids a non-developer', function () {
    $this->developer();
    $client = TestUser::create(['name' => 'Client', 'email' => 'c@x.com']);
    \YousefAman\FeedbackBoard\Facades\FeedbackBoard::resolveDevelopersUsing(fn ($u) => $u->name === 'Dev');

    Livewire::actingAs($client)->test(AgentKeys::class)->call('open')->assertForbidden();
    Livewire::actingAs($client)->test(AgentKeys::class)->set('name', 'x')->call('create')->assertForbidden();
    Livewire::actingAs($client)->test(AgentKeys::class)->call('revoke', 1)->assertForbidden();
    expect(FeedbackAgentKey::count())->toBe(0);
});

it('renders right to left in Arabic with the key left to right', function () {
    app()->setLocale('ar');

    $html = Livewire::actingAs($this->developer())->test(AgentKeys::class)
        ->call('open')->set('name', 'laptop')->call('create')->html();

    expect($html)->toContain('dir="rtl"')
        ->and($html)->toContain('اربط وكيل البرمجة')
        ->and($html)->toContain('أنشئ مفتاحًا')
        ->and($html)->toMatch('/<code[^>]*dir="ltr"|dir="ltr"[^>]*>\s*<code/')
        ->and($html)->toMatch('/dir="ltr"[^>]*>fbk_/');
});

it('answers a busy lock with the try again message and creates no key', function () {
    Sleep::fake(syncWithCarbon: true);
    $dev = $this->developer();
    $lock = Cache::store(config('feedback-board.destinations.lock_store'))
        ->lock('feedback-board:agent-keys:'.$dev->getMorphClass().':'.$dev->getKey(), 10);
    expect($lock->get())->toBeTrue();

    Livewire::actingAs($dev)->test(AgentKeys::class)->call('open')
        ->set('name', 'laptop')->call('create')
        ->assertHasErrors(['name'])
        ->assertSee(__('feedback-board::feedback-board.agents.busy'))
        ->assertDontSee('fbk_');

    $lock->release();
    expect(FeedbackAgentKey::count())->toBe(0);
});

function agentKeyRows(string $html): string
{
    preg_match_all('/<li[^>]*fb-agents__key.*?<\/li>/s', $html, $m);

    return implode("\n", $m[0]);
}

it('shows no level field while the ceiling is off and creates a notes key', function () {
    $component = Livewire::actingAs($this->developer())->test(AgentKeys::class)
        ->call('open')
        ->set('name', 'laptop')
        ->call('create')
        ->assertHasNoErrors();

    expect($component->html())->not->toContain(__('feedback-board::feedback-board.agents.level'))
        ->and(FeedbackAgentKey::query()->firstOrFail()->agentLevel()->value)->toBe('notes')
        ->and(agentKeyRows($component->html()))->not->toContain(__('feedback-board::feedback-board.agents.level_notes'));
});

it('offers the levels up to the ceiling and stores the one picked', function () {
    config()->set('feedback-board.mcp.outcomes', 'drafts');
    $t = fn (string $k) => __('feedback-board::feedback-board.agents.'.$k);

    $component = Livewire::actingAs($this->developer())->test(AgentKeys::class)
        ->call('open')
        ->assertSee($t('level_notes'))
        ->assertSee($t('level_drafts'))
        ->assertDontSee($t('level_send_hint'))
        ->set('name', 'laptop')
        ->set('level', 'drafts')
        ->call('create')
        ->assertHasNoErrors();

    expect(FeedbackAgentKey::query()->firstOrFail()->agentLevel()->value)->toBe('drafts')
        ->and($component->get('level'))->toBe('notes')
        ->and(agentKeyRows($component->html()))->toContain($t('level_drafts'));
});

it('rejects a level above the ceiling', function () {
    config()->set('feedback-board.mcp.outcomes', 'drafts');

    Livewire::actingAs($this->developer())->test(AgentKeys::class)
        ->call('open')
        ->set('name', 'laptop')
        ->set('level', 'send')
        ->call('create')
        ->assertHasErrors('level');

    expect(FeedbackAgentKey::count())->toBe(0);
});

it('offers and stores the send level under a send ceiling', function () {
    config()->set('feedback-board.mcp.outcomes', 'send');
    $t = fn (string $k) => __('feedback-board::feedback-board.agents.'.$k);

    Livewire::actingAs($this->developer())->test(AgentKeys::class)
        ->call('open')
        ->assertSee($t('level_send'))
        ->set('name', 'laptop')
        ->set('level', 'send')
        ->call('create')
        ->assertHasNoErrors();

    expect(FeedbackAgentKey::query()->firstOrFail()->agentLevel()->value)->toBe('send');
});
