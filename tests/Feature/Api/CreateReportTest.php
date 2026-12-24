<?php

use Illuminate\Support\Facades\{DB, Event, Exceptions, Route, URL};
use YousefAman\FeedbackBoard\Context\{AppInfo, InertiaPage, PageResolver, ReportContext};
use YousefAman\FeedbackBoard\Enums\FeedbackStatus;
use YousefAman\FeedbackBoard\Events\FeedbackItemCreated;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\Ui;
use YousefAman\FeedbackBoard\Tests\Fixtures\Context\OrdersController;
use YousefAman\FeedbackBoard\Tests\TestUser;

function apiCreate($test, array $body = [], array $headers = [])
{
    return $test->actingAs($test->user)->postJson(
        route('feedback-board.api.v1.reports.store'),
        $body + ['type' => 'bug', 'title' => 'Save fails'],
        $headers,
    );
}

beforeEach(function () {
    $this->user = TestUser::create(['name' => 'Lena Hart', 'email' => 'lena@x.com']);
});

it('creates a report for the signed-in user', function () {
    Event::fake([FeedbackItemCreated::class]);

    $response = apiCreate($this, ['type' => 'feature', 'title' => 'Dark mode', 'description' => 'Please'], ['User-Agent' => 'Probe/1.0'])
        ->assertCreated();

    $item = FeedbackItem::sole();
    $data = $response->json('data');
    expect(array_keys($data))->toEqualCanonicalizing(['id', 'url', 'attachments'])
        ->and(array_keys($data['attachments']))->toEqualCanonicalizing(['url', 'max_files', 'open_until'])
        ->and($data['id'])->toBe($item->id)
        ->and($data['url'])->toBe(Ui::reportsUrl($item->id))
        ->and($data['attachments']['url'])->toBe(route('feedback-board.api.v1.reports.attachments.store', $item->id))
        ->and($item->isReportedBy($this->user))->toBeTrue()
        ->and($item->type->value)->toBe('feature')
        ->and($item->title)->toBe('Dark mode')
        ->and($item->description)->toBe('Please')
        ->and($item->meta['user_agent'])->toBe('Probe/1.0')
        ->and($item->meta['locale'])->toBe(app()->getLocale());
    Event::assertDispatchedTimes(FeedbackItemCreated::class, 1);
});

it('never returns the context or meta', function () {
    $response = apiCreate($this)->assertCreated()
        ->assertJsonMissingPath('data.meta')
        ->assertJsonMissingPath('data.context');

    expect($response->getContent())->not->toContain('Lena')->not->toContain('lena@x.com');
});

it('answers 401 as JSON to a guest who sent no Accept header', function () {
    $this->call('POST', route('feedback-board.api.v1.reports.store'), [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/json');

    expect(FeedbackItem::count())->toBe(0);
});

it('refuses a user who may not report', function () {
    FeedbackBoard::resolveReportersUsing(fn () => false);

    apiCreate($this)->assertForbidden();

    expect(FeedbackItem::count())->toBe(0);
});

it('validates the fields', function (array $body, string $field) {
    apiCreate($this, $body)->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(FeedbackItem::count())->toBe(0);
})->with([
    'no title' => [['title' => ''], 'title'],
    'long title' => [['title' => str_repeat('a', 256)], 'title'],
    'unknown type' => [['type' => 'nope'], 'type'],
    'long description' => [['description' => str_repeat('a', 16001)], 'description'],
]);

it('ignores fields it does not know', function () {
    apiCreate($this, ['status' => 'closed', 'priority' => 'urgent', 'reporter_id' => 999])->assertCreated();

    $item = FeedbackItem::sole();
    expect($item->status)->toBe(FeedbackStatus::default())
        ->and($item->priority)->toBeNull()
        ->and($item->isReportedBy($this->user))->toBeTrue();
});

it('accepts a description of 16000 four-byte characters', function () {
    apiCreate($this, ['description' => str_repeat('😀', 16000)])->assertCreated();
});

it('takes the page URL from the body before the Referer', function () {
    apiCreate($this, ['page' => ['url' => 'https://host.test/a']], ['Referer' => 'https://host.test/b'])->assertCreated();

    expect(FeedbackItem::sole()->meta['url'])->toBe('https://host.test/a');
});

it('falls back to the Referer', function () {
    apiCreate($this, [], ['Referer' => 'https://host.test/b'])->assertCreated();
    expect(FeedbackItem::sole()->meta['url'])->toBe('https://host.test/b');

    FeedbackItem::query()->delete();
    apiCreate($this)->assertCreated();
    expect(FeedbackItem::sole()->meta['url'] ?? null)->toBeNull();
});

it('ignores a malformed page', function (mixed $page) {
    apiCreate($this, ['page' => $page])->assertCreated();

    expect(FeedbackItem::sole()->meta['url'] ?? null)->toBeNull();
})->with([
    'a string' => ['x'],
    'url as array' => [['url' => ['a']]],
    'url too long' => [['url' => str_repeat('a', 2049)]],
    'inertia as string' => [['inertia' => 'x']],
]);

it('saves the report when collecting the context fails', function () {
    Exceptions::fake();
    app()->bind(ReportContext::class, fn () => throw new RuntimeException('boom'));

    apiCreate($this)->assertCreated();

    expect(FeedbackItem::sole()->context())->toBeNull();
    Exceptions::assertReported(RuntimeException::class);
});

it('records the page context', function () {
    $root = realpath(__DIR__.'/../../..');
    app()->bind(PageResolver::class, fn () => new PageResolver($root));
    app()->bind(AppInfo::class, fn () => new AppInfo($root));
    Route::get('/ctx/orders/{order}/edit', [OrdersController::class, 'edit'])->name('ctx.orders.edit');
    Route::getRoutes()->refreshNameLookups();

    apiCreate($this, ['page' => ['url' => 'http://localhost/ctx/orders/15/edit']])->assertCreated();

    expect(FeedbackItem::sole()->context()['page']['handler']['class'])->toBe(OrdersController::class);
});

it('limits reports per user', function () {
    config()->set('feedback-board.api.rate_limit', 2);

    apiCreate($this)->assertCreated();
    apiCreate($this)->assertCreated();
    apiCreate($this)->assertStatus(429);
});

it('keeps a sub-directory base path in its URLs', function () {
    $endpoint = route('feedback-board.api.v1.reports.store');
    URL::forceRootUrl('https://host.test/app');
    URL::forceScheme('https');

    $data = $this->actingAs($this->user)->postJson($endpoint, ['type' => 'bug', 'title' => 'Save fails'])
        ->assertCreated()->json('data');

    expect($data['url'])->toStartWith('https://host.test/app/')
        ->and($data['attachments']['url'])->toStartWith('https://host.test/app/');
});

function apiInertiaRoot(): void
{
    $root = realpath(__DIR__.'/../../Fixtures/Context/inertia-app');
    app()->bind(InertiaPage::class, fn () => new InertiaPage($root));
}

it('records the Inertia page file', function () {
    apiInertiaRoot();

    apiCreate($this, ['page' => ['inertia' => ['component' => 'settings/profile']]])->assertCreated();

    expect(FeedbackItem::sole()->context()['page']['inertia'])
        ->toBe(['component' => 'settings/profile', 'file' => 'resources/js/pages/settings/profile.tsx']);
});

it('ignores an Inertia component with no file', function () {
    apiInertiaRoot();

    apiCreate($this, ['page' => ['inertia' => ['component' => 'nope/x']]])->assertCreated();

    expect(FeedbackItem::sole()->context()['page'] ?? [])->not->toHaveKey('inertia');
});

it('keeps the Inertia page when the URL matches no route', function () {
    apiInertiaRoot();

    apiCreate($this, ['page' => ['url' => 'https://x.test/none', 'inertia' => ['component' => 'settings/profile']]])->assertCreated();

    expect(FeedbackItem::sole()->context()['page']['inertia']['component'])->toBe('settings/profile');
});

it('does not look for the new report on a replica that may not have it yet', function (array $headers) {
    DB::connection()->setReadPdo(new PDO('sqlite::memory:'));

    apiCreate($this, headers: $headers)->assertCreated();
})->with(['without a key' => [[]], 'with one' => [['Idempotency-Key' => 'a1b2']]]);
