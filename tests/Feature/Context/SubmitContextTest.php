<?php

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Exceptions, Route, Storage};
use Livewire\Livewire;
use YousefAman\FeedbackBoard\Context\{AppInfo, ErrorBuffer, PageResolver, ReportContext};
use YousefAman\FeedbackBoard\Actions\CreateFeedbackItem;
use YousefAman\FeedbackBoard\Livewire\FeedbackForm;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Tests\Fixtures\Context\OrdersController;
use YousefAman\FeedbackBoard\Tests\TestUser;

function fbSubmitReport(TestUser $user, string $title = 'Save fails'): void
{
    Livewire::actingAs($user)->test(FeedbackForm::class)
        ->set('title', $title)
        ->call('submit')
        ->assertHasNoErrors();
}

// Livewire's test client drops custom headers on the call that submits, so the Referer is added to every request built.
function fbSendReferer(string $referer): void
{
    Request::setFactory(fn (...$args) => new Request(
        $args[0], $args[1], $args[2], $args[3], $args[4],
        $args[5] + ['HTTP_REFERER' => $referer], $args[6],
    ));
}

function fbSubmitError(string $class): array
{
    return ['at' => now()->toIso8601String(), 'class' => $class, 'message' => 'm'];
}

beforeEach(function () {
    Storage::fake('local');
    $root = realpath(__DIR__.'/../../..');
    app()->bind(PageResolver::class, fn () => new PageResolver($root));
    app()->bind(AppInfo::class, fn () => new AppInfo($root));
    Route::get('/ctx/orders/{order}/edit', [OrdersController::class, 'edit'])->name('ctx.orders.edit');
    Route::getRoutes()->refreshNameLookups();
    config()->set('feedback-board.context.errors.store', 'array');
    $this->user = TestUser::create(['name' => 'Lena', 'email' => 'l@x.com']);
});

afterEach(fn () => Request::setFactory(null));

it('stores the page and the app on a new report', function () {
    fbSendReferer('http://localhost/ctx/orders/15/edit?tab=1');
    fbSubmitReport($this->user);

    $item = FeedbackItem::sole();
    expect($item->context()['v'])->toBe(1)
        ->and($item->context()['page']['path'])->toBe('/ctx/orders/15/edit')
        ->and($item->context()['page']['handler']['file'])->toBe('tests/Fixtures/Context/OrdersController.php')
        ->and($item->context()['app']['environment'])->toBe('testing')
        ->and($item->meta['url'])->toBe('http://localhost/ctx/orders/15/edit?tab=1')
        ->and($item->meta)->toHaveKeys(['user_agent', 'locale']);
});

it('keeps the report of a browser that sends an address that is not UTF-8', function () {
    fbSendReferer("http://localhost/caf\xE9");
    fbSubmitReport($this->user);

    expect(FeedbackItem::sole())->title->toBe('Save fails')->meta->url->toBe('http://localhost/caf?');
});

it('stores the app but no page without a Referer', function () {
    fbSubmitReport($this->user);

    expect(FeedbackItem::sole()->context())->toHaveKey('app')->not->toHaveKey('page');
});

it('stores the user\'s recent errors when capture is on', function () {
    config()->set('feedback-board.context.errors.enabled', true);
    app(ErrorBuffer::class)->push($this->user, fbSubmitError('Boom'));

    fbSubmitReport($this->user);

    expect(array_column(FeedbackItem::sole()->context()['errors'], 'class'))->toBe(['Boom']);
});

it('gives a second report in the same minutes the same errors', function () {
    config()->set('feedback-board.context.errors.enabled', true);
    app(ErrorBuffer::class)->push($this->user, fbSubmitError('Boom'));

    fbSubmitReport($this->user, 'One');
    fbSubmitReport($this->user, 'Two');

    expect(FeedbackItem::count())->toBe(2);
    foreach (FeedbackItem::all() as $item) {
        expect(array_column($item->context()['errors'], 'class'))->toBe(['Boom']);
    }
});

it('stores no errors of another user', function () {
    config()->set('feedback-board.context.errors.enabled', true);
    $other = TestUser::create(['name' => 'Other', 'email' => 'o@x.com']);
    app(ErrorBuffer::class)->push($other, fbSubmitError('Theirs'));

    fbSubmitReport($this->user);

    expect(FeedbackItem::sole()->context())->not->toHaveKey('errors');
});

it('stores no context key while context is off', function () {
    config()->set('feedback-board.context.enabled', false);

    fbSubmitReport($this->user);

    $item = FeedbackItem::sole();
    expect(array_key_exists('context', $item->meta))->toBeFalse()
        ->and($item->context())->toBeNull();
});

it('saves the report without context when collection throws', function () {
    Exceptions::fake();
    app()->bind(ReportContext::class, fn () => throw new RuntimeException('down'));

    fbSubmitReport($this->user);

    expect(FeedbackItem::sole()->context())->toBeNull();
    Exceptions::assertReported(RuntimeException::class);
});

it('answers null for a report without context, and for a context that is not an array', function () {
    expect((new FeedbackItem)->context())->toBeNull()
        ->and((new FeedbackItem(['meta' => ['context' => 'x']]))->context())->toBeNull()
        ->and((new FeedbackItem(['meta' => ['context' => ['v' => 1]]]))->context())->toBe(['v' => 1]);
});

it('tells the reporter about errors only while capture is on', function () {
    $with = __('feedback-board::feedback-board.form.context_with_errors');
    Livewire::actingAs($this->user)->test(FeedbackForm::class)->assertDontSee($with);

    config()->set('feedback-board.context.errors.enabled', true);
    Livewire::actingAs($this->user)->test(FeedbackForm::class)->assertSee($with);

    config()->set('feedback-board.context.enabled', false);
    Livewire::actingAs($this->user)->test(FeedbackForm::class)->assertDontSee($with);
});

// Livewire's test client swaps in a handler that never reports, so the component is called directly.
it('saves the report when collection fails and the host\'s own reporting throws', function () {
    app()->bind(ReportContext::class, fn () => throw new RuntimeException('down'));
    app(ExceptionHandler::class)->reportable(fn (Throwable $e) => throw new LogicException('reporting is down'));

    $form = Livewire::actingAs($this->user)->test(FeedbackForm::class)->set('title', 'Save fails')->instance();
    $form->submit(app(CreateFeedbackItem::class), app(AttachmentStorage::class));

    expect(FeedbackItem::sole()->context())->toBeNull();
});

it('collects what it can when a part fails and the host\'s own reporting throws', function () {
    app()->bind(AppInfo::class, fn () => throw new RuntimeException('down'));
    app(ExceptionHandler::class)->reportable(fn (Throwable $e) => throw new LogicException('reporting is down'));

    $context = app(ReportContext::class)->collect(null, $this->user, Request::create('http://localhost/livewire/update', 'POST'));

    expect($context)->toBe(['v' => 1]);
});

it('stores the error a request threw as a report\'s context', function () {
    config()->set('feedback-board.context.errors.enabled', true);
    Route::middleware('web')->get('/ctx/boom', fn () => throw new RuntimeException('boom https://x.test/a?token=T'));

    $this->actingAs($this->user)->get('/ctx/boom')->assertStatus(500);
    fbSubmitReport($this->user);

    $error = FeedbackItem::sole()->context()['errors'][0];
    expect($error['class'])->toBe(RuntimeException::class)
        ->and($error['message'])->toBe('boom https://x.test/a');
});
