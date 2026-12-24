<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, Cache};
use Illuminate\Support\Sleep;
use YousefAman\FeedbackBoard\Api\{Once, Refusal};
use YousefAman\FeedbackBoard\Tests\TestUser;

/** Runs a creation that numbers itself, and says which number came back. */
function createOnce(?string $key, string $what = 'report'): int
{
    $request = Request::create('/', 'POST');
    $key === null || $request->headers->set('Idempotency-Key', $key);

    return Once::create($request, $what, fn (): int => ++test()->created);
}

beforeEach(function () {
    $this->created = 0;
    $this->actingAs($this->user = TestUser::create(['name' => 'Lena Hart']));
});

it('gives the first id again for the same key', function () {
    expect([createOnce('a1'), createOnce('a1'), createOnce('b2')])->toBe([1, 1, 2]);
});

it('creates every time without a usable key', function (?string $key) {
    expect([createOnce($key), createOnce($key)])->toBe([1, 2]);
})->with([
    'none' => [null],
    'empty' => [''],
    'too long' => [str_repeat('a', 201)],
    'a space' => ['a b'],
    'a letter outside ASCII' => ['مفتاح'],
    'a line break' => ["a\n"],
]);

it('takes the longest key', function () {
    expect([createOnce(str_repeat('a', 200)), createOnce(str_repeat('a', 200))])->toBe([1, 1]);
});

it('keeps purposes apart', function () {
    expect([createOnce('a1', 'report'), createOnce('a1', 'reply:7'), createOnce('a1', 'reply:8')])->toBe([1, 2, 3]);
});

it('keeps people apart, on two guards too', function () {
    config()->set('auth.guards.client', ['driver' => 'session', 'provider' => 'users']);
    $first = createOnce('a1');

    Auth::login(TestUser::create(['name' => 'Yara']));
    $second = createOnce('a1');

    Auth::shouldUse('client');
    Auth::login($this->user);
    $third = createOnce('a1');

    expect([$first, $second, $third])->toBe([1, 2, 3]);
});

it('forgets a key after an hour', function () {
    createOnce('a1');

    $this->travel(59)->minutes();
    expect(createOnce('a1'))->toBe(1);

    $this->travel(2)->minutes();
    expect(createOnce('a1'))->toBe(2);
});

it('remembers nothing when the creation fails', function () {
    $request = Request::create('/', 'POST');
    $request->headers->set('Idempotency-Key', 'a1');

    expect(fn () => Once::create($request, 'report', fn () => throw new RuntimeException('boom')))->toThrow(RuntimeException::class, 'boom')
        ->and(createOnce('a1'))->toBe(1);
});

it('waits for the first request, then refuses with busy', function () {
    Sleep::fake(syncWithCarbon: true); // Lock::block() waits on the clock; the faked sleep advances it
    $request = Request::create('/', 'POST');
    $request->headers->set('Idempotency-Key', 'a1');
    $started = now();
    $refusal = null;

    Once::create($request, 'report', function () use (&$refusal): int {
        try {
            createOnce('a1');
        } catch (Refusal $e) {
            $refusal = $e;
        }

        return 5;
    });

    expect($refusal?->render()->getData(true))->toBe(['message' => 'Try again in a moment.', 'code' => 'busy'])
        ->and($started->diffInSeconds(now()))->toBeGreaterThan(9)->toBeLessThanOrEqual(10)
        ->and($this->created)->toBe(0)
        ->and(createOnce('a1'))->toBe(5);
});

it('uses the store the package takes its locks in', function () {
    config()->set('cache.stores.shared', ['driver' => 'array']);
    config()->set('feedback-board.destinations.lock_store', 'shared');
    createOnce('a1');

    Cache::store()->clear();
    expect(createOnce('a1'))->toBe(1);

    Cache::store('shared')->clear();
    expect(createOnce('a1'))->toBe(2);
});
