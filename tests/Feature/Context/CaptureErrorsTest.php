<?php

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\ErrorHandler\Error\FatalError;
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

it('writes to the buffer only once the response is sent', function () {
    $user = TestUser::create(['name' => 'A']);
    $during = null;
    // Registered after the package's callback, so it runs after the capture, still inside the host's reporting.
    app(ExceptionHandler::class)->reportable(function (RuntimeException $e) use (&$during, $user): void {
        $during = app(ErrorBuffer::class)->recent($user, 15, 3);
    });
    $this->actingAs($user)->get('/ctx/boom')->assertStatus(500);
    expect($during)->toBe([])
        ->and(app(ErrorBuffer::class)->recent($user, 15, 3))->toHaveCount(1);
});

it('buffers each exception reported in one request once', function () {
    Route::middleware('web')->get('/ctx/twice', function () {
        report(new RuntimeException('first'));
        throw new RuntimeException('second');
    });
    $user = TestUser::create(['name' => 'A']);
    $this->actingAs($user)->get('/ctx/twice')->assertStatus(500);
    expect(array_column(app(ErrorBuffer::class)->recent($user, 15, 5), 'message'))->toBe(['second', 'first']);
});

it('does not push a request\'s errors again when a later request ends', function () {
    Route::middleware('web')->get('/ctx/ok', fn () => 'ok');
    $user = TestUser::create(['name' => 'A']);
    $this->actingAs($user)->get('/ctx/boom')->assertStatus(500);
    $this->get('/ctx/ok')->assertOk();
    expect(app(ErrorBuffer::class)->recent($user, 15, 5))->toHaveCount(1);
});

it('buffers nothing for a fatal error', function () {
    Route::middleware('web')->get('/ctx/fatal', fn () => throw new FatalError('Allowed memory size exhausted', 0, [
        'type' => E_ERROR, 'message' => 'Allowed memory size exhausted', 'file' => __FILE__, 'line' => __LINE__,
    ]));
    $user = TestUser::create(['name' => 'A']);
    $this->actingAs($user)->get('/ctx/fatal')->assertStatus(500);
    expect(app(ErrorBuffer::class)->recent($user, 15, 3))->toBe([]);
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

it('does not resolve the capture while capture is off', function () {
    $built = 0;
    app()->bind(CaptureErrors::class, function () use (&$built) {
        $built++;

        return new CaptureErrors(app(ErrorBuffer::class), base_path());
    });

    config()->set('feedback-board.context.errors.enabled', false);
    report(new RuntimeException('x'));
    config()->set('feedback-board.context.errors.enabled', true);
    config()->set('feedback-board.context.enabled', false);
    report(new RuntimeException('x'));
    config()->set('feedback-board.context.enabled', true);
    report(new FatalError('oom', 0, ['type' => E_ERROR, 'message' => 'oom', 'file' => __FILE__, 'line' => __LINE__]));

    expect($built)->toBe(0);

    report(new RuntimeException('x'));
    expect($built)->toBe(1);
});
