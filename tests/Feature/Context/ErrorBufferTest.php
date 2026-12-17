<?php

use Illuminate\Support\Facades\Cache;
use YousefAman\FeedbackBoard\Context\ErrorBuffer;
use YousefAman\FeedbackBoard\Tests\TestUser;

function fbError(string $message): array
{
    return ['at' => now()->toIso8601String(), 'class' => RuntimeException::class, 'message' => $message];
}

beforeEach(function () {
    config()->set('feedback-board.context.errors.store', 'array');
});

it('returns a user\'s errors newest first', function () {
    $user = TestUser::create(['name' => 'A']);
    $buffer = new ErrorBuffer;
    $buffer->push($user, fbError('first'));
    $buffer->push($user, fbError('second'));

    expect(array_column($buffer->recent($user, 15, 3), 'message'))->toBe(['second', 'first']);
});

it('keeps the last five', function () {
    $user = TestUser::create(['name' => 'A']);
    $buffer = new ErrorBuffer;

    foreach (range(1, 7) as $n) {
        $buffer->push($user, fbError('error '.$n));
    }

    expect(array_column($buffer->recent($user, 60, 10), 'message'))
        ->toBe(['error 7', 'error 6', 'error 5', 'error 4', 'error 3']);
});

it('leaves out errors older than the window', function () {
    $user = TestUser::create(['name' => 'A']);
    $buffer = new ErrorBuffer;

    $this->travelTo(now()->subMinutes(20));
    $buffer->push($user, fbError('old'));
    $this->travelBack();
    $buffer->push($user, fbError('new'));

    expect(array_column($buffer->recent($user, 15, 10), 'message'))->toBe(['new']);
});

it('returns at most the requested number', function () {
    $user = TestUser::create(['name' => 'A']);
    $buffer = new ErrorBuffer;

    foreach (range(1, 4) as $n) {
        $buffer->push($user, fbError('error '.$n));
    }

    expect(array_column($buffer->recent($user, 15, 2), 'message'))->toBe(['error 4', 'error 3'])
        ->and($buffer->recent($user, 15, 0))->toBe([]);
});

it('keeps users apart, also two models with the same key', function () {
    $a = TestUser::create(['name' => 'A']);
    $b = TestUser::create(['name' => 'B']);
    $other = (new class extends TestUser {})->forceFill(['id' => $a->getKey()]);
    $buffer = new ErrorBuffer;

    $buffer->push($a, fbError('a'));
    $buffer->push($b, fbError('b'));
    $buffer->push($other, fbError('other'));

    expect(array_column($buffer->recent($a, 15, 3), 'message'))->toBe(['a'])
        ->and(array_column($buffer->recent($b, 15, 3), 'message'))->toBe(['b'])
        ->and(array_column($buffer->recent($other, 15, 3), 'message'))->toBe(['other']);
});

it('expires after thirty minutes', function () {
    $user = TestUser::create(['name' => 'A']);
    $buffer = new ErrorBuffer;
    $buffer->push($user, fbError('x'));

    $this->travel(29)->minutes();
    expect($buffer->recent($user, 60, 10))->toHaveCount(1);

    $this->travel(2)->minutes();
    expect($buffer->recent($user, 60, 10))->toBe([]);
});

it('never returns an error older than thirty minutes, even while newer ones keep the key alive', function () {
    $user = TestUser::create(['name' => 'A']);
    $buffer = new ErrorBuffer;
    $buffer->push($user, fbError('old'));

    $this->travel(25)->minutes();
    $buffer->push($user, fbError('new'));

    $this->travel(10)->minutes();
    expect(array_column($buffer->recent($user, 60, 10), 'message'))->toBe(['new']);
});

it('drops errors older than thirty minutes when it writes a new one', function () {
    $user = TestUser::create(['name' => 'A']);
    $key = 'feedback-board:errors:'.sha1($user->getMorphClass().'|'.$user->getKey());
    $buffer = new ErrorBuffer;
    $buffer->push($user, fbError('old'));

    $this->travel(25)->minutes();
    $buffer->push($user, fbError('middle'));

    $this->travel(10)->minutes();
    $buffer->push($user, fbError('new'));

    expect(array_column(Cache::store('array')->get($key), 'message'))->toBe(['new', 'middle']);
});

it('ignores anything else stored under its key', function () {
    $user = TestUser::create(['name' => 'A']);
    $key = 'feedback-board:errors:'.sha1($user->getMorphClass().'|'.$user->getKey());
    foreach (['a string', [['no' => 'at'], 'x', ['at' => 'not a date']], 42] as $junk) {
        Cache::store('array')->put($key, $junk, 60);
        expect((new ErrorBuffer)->recent($user, 15, 3))->toBe([]);
    }
});
