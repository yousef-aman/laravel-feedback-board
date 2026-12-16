<?php

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use YousefAman\FeedbackBoard\Context\CaptureErrors;
use YousefAman\FeedbackBoard\Context\ErrorBuffer;
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(function () {
    Route::middleware('web')->get('/ctx/boom', fn () => throw new RuntimeException('boom https://x.test/a?token=T'));
    Route::middleware('web')->get('/ctx/invalid', fn () => throw ValidationException::withMessages(['name' => 'Required.']));

    config()->set('feedback-board.context.enabled', true);
    config()->set('feedback-board.context.errors.enabled', true);
    config()->set('feedback-board.context.errors.store', 'array');
});

it('buffers a reported exception for the signed-in user', function () {
    $user = TestUser::create(['name' => 'A']);
    $this->actingAs($user)->get('/ctx/boom')->assertStatus(500);
    $errors = app(ErrorBuffer::class)->recent($user, 15, 3);
    expect($errors)->toHaveCount(1)
        ->and($errors[0]['message'])->toBe('boom https://x.test/a')
        ->and($errors[0]['request']['path'])->toBe('/ctx/boom');
});

it('buffers nothing for a guest', function () {
    $user = TestUser::create(['name' => 'A']);
    $this->get('/ctx/boom')->assertStatus(500);
    expect(app(ErrorBuffer::class)->recent($user, 15, 3))->toBe([]);
});

it('buffers nothing for an exception the app does not report', function () {
    $user = TestUser::create(['name' => 'A']);
    $this->actingAs($user)->get('/ctx/invalid')->assertRedirect();
    expect(app(ErrorBuffer::class)->recent($user, 15, 3))->toBe([]);
});

it('buffers nothing outside a web request', function () {
    $user = TestUser::create(['name' => 'A']);
    $this->actingAs($user);
    report(new RuntimeException('x'));
    expect(app(ErrorBuffer::class)->recent($user, 15, 3))->toBe([]);
});

it('buffers nothing while error capture is off', function () {
    config()->set('feedback-board.context.errors.enabled', false);
    $user = TestUser::create(['name' => 'A']);
    $this->actingAs($user)->get('/ctx/boom')->assertStatus(500);
    expect(app(ErrorBuffer::class)->recent($user, 15, 3))->toBe([]);
});

it('buffers nothing while context is off', function () {
    config()->set('feedback-board.context.enabled', false);
    $user = TestUser::create(['name' => 'A']);
    $this->actingAs($user)->get('/ctx/boom')->assertStatus(500);
    expect(app(ErrorBuffer::class)->recent($user, 15, 3))->toBe([]);
});

it('never resolves the user itself', function () {
    // Laravel's own handler loads the user for its log context after the callbacks run,
    // so the capture is called directly, inside a route, to see what it alone does.
    Route::middleware('web')->get('/ctx/direct', function () {
        DB::enableQueryLog();
        app(CaptureErrors::class)(new RuntimeException('x'));

        return ['queries' => count(DB::getQueryLog()), 'hasUser' => Auth::guard('web')->hasUser()];
    });
    $user = TestUser::create(['name' => 'A']);
    // Signed in by session only: the guard knows an id but has not loaded the user.
    $this->withSession([Auth::guard('web')->getName() => $user->getKey()])
        ->getJson('/ctx/direct')->assertExactJson(['queries' => 0, 'hasUser' => false]);
    expect(app(ErrorBuffer::class)->recent($user, 15, 3))->toBe([]);
});

it('neither throws nor reports when the cache store fails', function () {
    $seen = [];
    app(ExceptionHandler::class)->reportable(function (Throwable $e) use (&$seen): void { $seen[] = $e::class; });
    config()->set('feedback-board.context.errors.store', 'no-such-store');
    $this->actingAs(TestUser::create(['name' => 'A']))->get('/ctx/boom')->assertStatus(500);
    expect($seen)->toBe([RuntimeException::class]);
});

it('does not stop the host\'s own reporting', function () {
    // A callback registered after the package's still runs: the package's did not return false.
    $seen = 0;
    app(ExceptionHandler::class)->reportable(function (RuntimeException $e) use (&$seen): void { $seen++; });
    $this->actingAs(TestUser::create(['name' => 'A']))->get('/ctx/boom');
    expect($seen)->toBe(1);
});
