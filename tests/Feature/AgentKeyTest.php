<?php

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\{Cache, DB};
use Illuminate\Support\Sleep;
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Models\FeedbackAgentKey;
use YousefAman\FeedbackBoard\Tests\TestUser;

function agentOwner(string $email = 'd@x.com'): TestUser
{
    return TestUser::create(['name' => 'Dev', 'email' => $email]);
}

it('issues a key shown once and stores only its hash', function () {
    $user = agentOwner();
    ['key' => $key, 'plain' => $plain] = FeedbackAgentKey::issue($user, "Yousef's laptop");

    expect($plain)->toMatch('/^fbk_[A-Za-z0-9]{48}$/')
        ->and($key->key_hash)->toBe(hash('sha256', $plain))
        ->and(array_values((array) DB::table('feedback_agent_keys')->first()))->not->toContain($plain)
        ->and($key->owner->is($user))->toBeTrue();
});

it('finds a key by its plain value', function () {
    ['key' => $key, 'plain' => $plain] = FeedbackAgentKey::issue(agentOwner(), 'laptop');

    expect(FeedbackAgentKey::findByPlain($plain)?->is($key))->toBeTrue()
        ->and(FeedbackAgentKey::findByPlain($plain.'x'))->toBeNull()
        ->and(FeedbackAgentKey::findByPlain('fbk_short'))->toBeNull()
        ->and(FeedbackAgentKey::findByPlain('abc'))->toBeNull()
        ->and(FeedbackAgentKey::findByPlain(''))->toBeNull();
});

it('refuses the eleventh key of one owner', function () {
    $user = agentOwner();
    foreach (range(1, 10) as $i) {
        FeedbackAgentKey::issue($user, "key $i");
    }

    expect(fn () => FeedbackAgentKey::issue($user, 'one too many'))->toThrow(LengthException::class)
        ->and(FeedbackAgentKey::issue(agentOwner('o@x.com'), 'other')['key']->exists)->toBeTrue();
});

it('writes last used at most once a minute', function () {
    ['key' => $key] = FeedbackAgentKey::issue(agentOwner(), 'laptop');

    $key->touchUsed();
    $first = $key->fresh()->last_used_at;
    expect($first)->not->toBeNull();

    $this->travel(30)->seconds();
    $key->touchUsed();
    expect($key->fresh()->last_used_at->equalTo($first))->toBeTrue();

    $this->travel(31)->seconds();
    $key->touchUsed();
    expect($key->fresh()->last_used_at->equalTo($first))->toBeFalse();
});

it("lists an owner's keys newest first, and nobody else's", function () {
    $user = agentOwner();
    $other = agentOwner('o@x.com');
    $a = FeedbackAgentKey::issue($user, 'a')['key'];
    $this->travel(5)->seconds();
    $b = FeedbackAgentKey::issue($user, 'b')['key'];
    FeedbackAgentKey::issue($other, 'theirs');

    expect(FeedbackAgentKey::ownedBy($user)->pluck('id')->all())->toBe([$b->id, $a->id]);
});

it('is not available while turned off', function () {
    expect(AgentAccess::available())->toBeFalse();
});

it('counts an owner\'s keys without an ORDER BY, which PostgreSQL rejects in an aggregate', function () {
    $queries = [];
    DB::listen(function ($q) use (&$queries) { $queries[] = $q->sql; });

    FeedbackAgentKey::issue(agentOwner(), 'laptop');

    $counts = array_filter($queries, fn ($sql) => str_contains($sql, 'count(*)'));
    expect($counts)->not->toBeEmpty();
    foreach ($counts as $sql) {
        expect($sql)->not->toContain('order by');
    }
});

it('fails with a lock timeout while another request holds the owner\'s lock', function () {
    Sleep::fake(syncWithCarbon: true);
    $user = agentOwner();
    $lock = Cache::store(config('feedback-board.destinations.lock_store'))
        ->lock('feedback-board:agent-keys:'.$user->getMorphClass().':'.$user->getKey(), 10);
    expect($lock->get())->toBeTrue();

    try {
        expect(fn () => FeedbackAgentKey::issue($user, 'blocked'))->toThrow(LockTimeoutException::class)
            ->and(FeedbackAgentKey::ownedBy($user)->count())->toBe(0);
    } finally {
        $lock->release();
    }
});
