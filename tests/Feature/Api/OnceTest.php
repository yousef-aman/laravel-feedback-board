<?php

use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, Cache, DB};
use Illuminate\Support\Sleep;
use YousefAman\FeedbackBoard\Api\{Once, Refusal};
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Tests\TestUser;

/** Creates a report, the first being 1, and says which one came back. */
function createOnce(?string $key, string $what = 'report', ?Closure $create = null): int
{
    $request = Request::create('/', 'POST');
    $key === null || $request->headers->set('Idempotency-Key', $key);

    return Once::create($request, $what, FeedbackItem::class, $create ?? fn (Closure $remember) => $remember(FeedbackItem::factory()->create()))->id;
}

beforeEach(function () {
    $this->actingAs($this->user = TestUser::create(['name' => 'Lena Hart']));
});

it('gives the first one again for the same key', function () {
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

it('creates again when nothing was made', function () {
    expect(fn () => createOnce('a1', create: fn () => throw new RuntimeException('boom')))->toThrow(RuntimeException::class, 'boom')
        ->and(createOnce('a1'))->toBe(1);
});

it('remembers what was made when something after it fails', function () {
    expect(fn () => createOnce('a1', create: function (Closure $remember) {
        $remember(FeedbackItem::factory()->create());

        throw new RuntimeException('The mail server is down.');
    }))->toThrow(RuntimeException::class);

    expect(createOnce('a1'))->toBe(1)->and(FeedbackItem::count())->toBe(1);
});

it('creates again when what was made is rolled back, whoever has its number now', function () {
    expect(fn () => createOnce('a1', create: fn (Closure $remember) => DB::transaction(function () use ($remember) {
        $remember(FeedbackItem::factory()->create());

        throw new RuntimeException('boom');
    })))->toThrow(RuntimeException::class);

    $other = FeedbackItem::factory()->create();

    expect(createOnce('a1'))->not->toBe($other->id)
        ->and(FeedbackItem::count())->toBe(2);
});

it('creates again when what was made is gone', function () {
    createOnce('a1');
    createOnce('b2');
    FeedbackItem::find(1)->delete();

    expect(createOnce('a1'))->toBe(3);
});

it('waits for the first request, then refuses with busy', function () {
    Sleep::fake(syncWithCarbon: true); // Lock::block() waits on the clock; the faked sleep advances it
    $started = now();
    $refusal = null;

    createOnce('a1', create: function (Closure $remember) use (&$refusal) {
        try {
            createOnce('a1');
        } catch (Refusal $e) {
            $refusal = $e;
        }

        return $remember(FeedbackItem::factory()->create());
    });

    expect($refusal?->render()->getData(true))->toBe(['message' => 'Try again in a moment.', 'code' => 'busy'])
        ->and($started->diffInSeconds(now()))->toBeGreaterThan(9)->toBeLessThanOrEqual(10)
        ->and(FeedbackItem::count())->toBe(1)
        ->and(createOnce('a1'))->toBe(1);
});

it('answers at once when the first request still sends its mails', function () {
    Sleep::fake();
    $repeat = null;

    createOnce('a1', create: function (Closure $remember) use (&$repeat) {
        $made = $remember(FeedbackItem::factory()->create());
        $repeat = createOnce('a1');

        return $made;
    });

    expect($repeat)->toBe(1)->and(FeedbackItem::count())->toBe(1);
    Sleep::assertNeverSlept();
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

it('works in a store that has no locks', function () {
    $values = new ArrayStore;
    $store = Mockery::mock(Store::class);
    foreach (['get', 'put', 'forget'] as $method) {
        $store->shouldReceive($method)->andReturnUsing($values->$method(...));
    }
    Cache::extend('plain', fn () => Cache::repository($store));
    config()->set('cache.stores.plain', ['driver' => 'plain']);
    config()->set('feedback-board.destinations.lock_store', 'plain');

    expect([createOnce('a1'), createOnce('a1'), createOnce('b2')])->toBe([1, 1, 2]);
});
