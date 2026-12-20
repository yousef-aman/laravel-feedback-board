<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use YousefAman\FeedbackBoard\Context\AppInfo;
use YousefAman\FeedbackBoard\Context\ErrorBuffer;
use YousefAman\FeedbackBoard\Context\InertiaPage;
use YousefAman\FeedbackBoard\Context\PageResolver;
use YousefAman\FeedbackBoard\Context\ReportContext;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Tests\Fixtures\Context\OrdersController;
use YousefAman\FeedbackBoard\Tests\TestUser;

function fbBufferError(string $class, ?string $at = null, array $extra = []): array
{
    return ['at' => $at ?? now()->toIso8601String(), 'class' => $class, 'message' => 'm', ...$extra];
}

beforeEach(function () {
    $root = realpath(__DIR__.'/../../..');
    app()->bind(PageResolver::class, fn () => new PageResolver($root));
    app()->bind(AppInfo::class, fn () => new AppInfo($root));
    Route::get('/ctx/orders/{order}/edit', [OrdersController::class, 'edit'])->name('ctx.orders.edit');
    Route::getRoutes()->refreshNameLookups();
    config()->set('feedback-board.context.errors.store', 'array');
    $this->current = Request::create('http://localhost/livewire/update', 'POST');
    $this->url = 'http://localhost/ctx/orders/15/edit';
});

it('collects the page and the app', function () {
    $context = app(ReportContext::class)->collect($this->url, null, $this->current);

    expect($context['v'])->toBe(1)
        ->and($context['page']['handler']['class'])->toBe(OrdersController::class)
        ->and($context['app']['stack']['framework'])->toBe('laravel')
        ->and($context)->not->toHaveKey('errors');
});

it('returns null while context is off', function () {
    config()->set('feedback-board.context.enabled', false);

    expect(app(ReportContext::class)->collect($this->url, null, $this->current))->toBeNull();
});

it('uses the defaults when the published config has no context key', function () {
    config()->set('feedback-board.context', null);
    $context = app(ReportContext::class)->collect($this->url, null, $this->current);

    expect($context)->toHaveKeys(['v', 'page', 'app'])->not->toHaveKey('errors');
});

it('adds the user\'s recent errors when capture is on', function () {
    config()->set('feedback-board.context.errors.enabled', true);
    $user = TestUser::create(['name' => 'A']);
    app(ErrorBuffer::class)->push($user, fbBufferError('First'));
    app(ErrorBuffer::class)->push($user, fbBufferError('Second'));

    $context = app(ReportContext::class)->collect(null, $user, $this->current);

    expect(array_column($context['errors'], 'class'))->toBe(['Second', 'First']);
});

it('leaves errors out while capture is off, for a guest, and when there are none', function () {
    $user = TestUser::create(['name' => 'A']);
    app(ErrorBuffer::class)->push($user, fbBufferError('First'));

    expect(app(ReportContext::class)->collect(null, $user, $this->current))->not->toHaveKey('errors');

    config()->set('feedback-board.context.errors.enabled', true);
    expect(app(ReportContext::class)->collect(null, null, $this->current))->not->toHaveKey('errors');

    $other = TestUser::create(['name' => 'B']);
    expect(app(ReportContext::class)->collect(null, $other, $this->current))->not->toHaveKey('errors');
});

it('takes at most the configured number, within the configured window', function () {
    config()->set('feedback-board.context.errors.enabled', true);
    config()->set('feedback-board.context.errors.max', 2);
    config()->set('feedback-board.context.errors.window', 10);
    $user = TestUser::create(['name' => 'A']);
    $buffer = app(ErrorBuffer::class);
    $buffer->push($user, fbBufferError('Old', now()->subMinutes(20)->toIso8601String()));
    $buffer->push($user, fbBufferError('Mid', now()->subMinutes(5)->toIso8601String()));
    $buffer->push($user, fbBufferError('New', now()->subMinute()->toIso8601String()));

    $context = app(ReportContext::class)->collect(null, $user, $this->current);

    expect(array_column($context['errors'], 'class'))->toBe(['New', 'Mid']);
});

it('runs every error through the host filter', function () {
    config()->set('feedback-board.context.errors.enabled', true);
    FeedbackBoard::filterCapturedErrorsUsing(fn ($e) => $e['class'] === 'Secret' ? null : $e);
    $user = TestUser::create(['name' => 'A']);
    app(ErrorBuffer::class)->push($user, fbBufferError('Public'));
    app(ErrorBuffer::class)->push($user, fbBufferError('Secret'));

    $context = app(ReportContext::class)->collect(null, $user, $this->current);

    expect(array_column($context['errors'], 'class'))->toBe(['Public']);
});

it('keeps the other parts when one part fails', function () {
    Exceptions::fake();
    app()->bind(PageResolver::class, fn () => throw new RuntimeException('resolver down'));

    $context = app(ReportContext::class)->collect($this->url, null, $this->current);

    expect($context)->toHaveKey('app')->not->toHaveKey('page');
    Exceptions::assertReportedCount(1);
});

it('keeps the other parts when the error store is not defined', function () {
    Exceptions::fake();
    config()->set('feedback-board.context.errors.enabled', true);
    config()->set('feedback-board.context.errors.store', 'nowhere');
    $user = TestUser::create(['name' => 'A']);

    $context = app(ReportContext::class)->collect($this->url, $user, $this->current);

    expect($context)->toHaveKeys(['page', 'app'])->not->toHaveKey('errors');
    Exceptions::assertReportedCount(1);
});

it('reports once when several parts fail', function () {
    Exceptions::fake();
    app()->bind(PageResolver::class, fn () => throw new RuntimeException('resolver down'));
    app()->bind(AppInfo::class, fn () => throw new RuntimeException('app down'));

    $context = app(ReportContext::class)->collect($this->url, null, $this->current);

    expect($context)->toBe(['v' => 1]);
    Exceptions::assertReportedCount(1);
});

it('drops frames, then the oldest errors, to stay under 16 KB', function () {
    config()->set('feedback-board.context.errors.enabled', true);
    FeedbackBoard::filterCapturedErrorsUsing(fn ($e) => [...$e, 'message' => str_repeat('x', 7000)]);
    $user = TestUser::create(['name' => 'A']);
    $frames = array_fill(0, 8, ['file' => 'app/Some/Class.php', 'line' => 10, 'function' => 'handle']);

    foreach (['One', 'Two', 'Three'] as $class) {
        app(ErrorBuffer::class)->push($user, fbBufferError($class, null, ['message' => str_repeat('y', 500), 'frames' => $frames]));
    }

    $context = app(ReportContext::class)->collect(null, $user, $this->current);

    expect(strlen(json_encode($context)))->toBeLessThan(ReportContext::MAX_BYTES)
        ->and($context['errors'][0])->not->toHaveKey('frames')
        ->and(array_column($context['errors'], 'class'))->toBe(['Three', 'Two']);
});

it('drops errors that cannot be encoded', function () {
    config()->set('feedback-board.context.errors.enabled', true);
    FeedbackBoard::filterCapturedErrorsUsing(fn ($e) => [...$e, 'message' => "\xB1\x31"]);
    $user = TestUser::create(['name' => 'A']);
    app(ErrorBuffer::class)->push($user, fbBufferError('Bad'));

    $context = app(ReportContext::class)->collect(null, $user, $this->current);

    expect($context)->not->toHaveKey('errors')
        ->and(json_encode($context))->not->toBeFalse();
});

it('keeps the route part when the Inertia lookup throws, and the reverse', function () {
    Exceptions::fake();
    $root = realpath(__DIR__.'/../../Fixtures/Context/inertia-app');
    $reports = app(ReportContext::class);

    app()->bind(InertiaPage::class, fn () => throw new RuntimeException('down'));
    $context = $reports->collect($this->url, null, $this->current, 'settings/profile');
    expect($context['page']['handler']['class'])->toBe(OrdersController::class)
        ->and($context['page'])->not->toHaveKey('inertia');

    app()->bind(InertiaPage::class, fn () => new InertiaPage($root));
    app()->bind(PageResolver::class, fn () => throw new RuntimeException('down'));
    $context = $reports->collect($this->url, null, $this->current, 'settings/profile');
    expect($context['page'])->toBe(['inertia' => ['component' => 'settings/profile', 'file' => 'resources/js/pages/settings/profile.tsx']])
        ->and($context)->toHaveKey('app');
});

it('leaves the form\'s three-argument call unchanged', function () {
    app()->bind(InertiaPage::class, fn () => new InertiaPage(realpath(__DIR__.'/../../Fixtures/Context/inertia-app')));

    $context = app(ReportContext::class)->collect($this->url, null, $this->current);

    expect($context['page'])->not->toHaveKey('inertia');
});
