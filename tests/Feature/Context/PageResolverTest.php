<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use YousefAman\FeedbackBoard\Context\PageResolver;
use YousefAman\FeedbackBoard\Tests\Fixtures\Context\OrdersComponent;
use YousefAman\FeedbackBoard\Tests\Fixtures\Context\OrdersController;
use YousefAman\FeedbackBoard\Tests\Fixtures\Context\ShowInvoice;

function fbResolve(?string $url, ?Request $current = null): ?array
{
    return (new PageResolver(realpath(__DIR__.'/../../..')))
        ->resolve($url, $current ?? Request::create('http://localhost/livewire/update', 'POST'));
}

beforeEach(function () {
    Route::get('/ctx/orders/{order}/edit', [OrdersController::class, 'edit'])->name('ctx.orders.edit');
    Route::get('/ctx/invoice', ShowInvoice::class);
    Route::get('/ctx/closure', fn () => 'x');
    Route::get('/ctx/livewire', OrdersComponent::class);
    Route::view('/ctx/view', 'feedback-board::pages.feedback')->name('ctx.view');
    Route::domain('shop.localhost')->get('/ctx/domain', [OrdersController::class, 'edit']);
    Route::get('/ctx/gone', 'App\\Gone@show');
    Route::getRoutes()->refreshNameLookups();
});

it('resolves a controller method', function () {
    $page = fbResolve('http://localhost/ctx/orders/15/edit?tab=items');
    expect($page['path'])->toBe('/ctx/orders/15/edit')
        ->and($page['route'])->toBe(['name' => 'ctx.orders.edit', 'uri' => 'ctx/orders/{order}/edit'])
        ->and($page['handler']['kind'])->toBe('controller')
        ->and($page['handler']['class'])->toBe(OrdersController::class)
        ->and($page['handler']['method'])->toBe('edit')
        ->and($page['handler']['file'])->toBe('tests/Fixtures/Context/OrdersController.php')
        ->and($page['handler']['line'])->toBe((new ReflectionMethod(OrdersController::class, 'edit'))->getStartLine());
});

it('resolves an invokable controller', function () {
    $handler = fbResolve('http://localhost/ctx/invoice')['handler'];
    expect($handler['kind'])->toBe('controller')
        ->and($handler['class'])->toBe(ShowInvoice::class)
        ->and($handler['method'])->toBe('__invoke')
        ->and($handler['file'])->toBe('tests/Fixtures/Context/ShowInvoice.php');
});

it('resolves a closure', function () {
    $handler = fbResolve('http://localhost/ctx/closure')['handler'];
    expect($handler['kind'])->toBe('closure')
        ->and($handler['file'])->toBe('tests/Feature/Context/PageResolverTest.php')
        ->and($handler['line'])->toBeInt()
        ->and($handler)->not->toHaveKeys(['class', 'method']);
});

it('resolves a Livewire page component', function () {
    $handler = fbResolve('http://localhost/ctx/livewire')['handler'];
    expect($handler['kind'])->toBe('livewire')
        ->and($handler['class'])->toBe(OrdersComponent::class)
        ->and($handler['file'])->toBe('tests/Fixtures/Context/OrdersComponent.php')
        ->and($handler)->not->toHaveKey('method');
});

it('resolves a view route', function () {
    expect(fbResolve('http://localhost/ctx/view')['handler'])
        ->toBe(['kind' => 'view', 'file' => 'resources/views/pages/feedback.blade.php']);
});

it('resolves a Route::livewire() page', function () {
    Route::livewire('/ctx/lw', OrdersComponent::class);

    $page = fbResolve('http://localhost/ctx/lw');

    expect($page)->toHaveKey('route')
        ->and($page['handler']['kind'])->toBe('livewire')
        ->and($page['handler']['class'])->toBe(OrdersComponent::class);
})->skip(fn () => ! Route::hasMacro('livewire'));

it('leaves the handler out for a Route::livewire() page given a component name', function () {
    Route::livewire('/ctx/lw-name', 'pages::no-such-component');

    $page = fbResolve('http://localhost/ctx/lw-name');

    expect($page)->toHaveKey('route')->and($page)->not->toHaveKey('handler');
})->skip(fn () => ! Route::hasMacro('livewire'));

it('resolves a page of Filament\'s React panels, which all have one controller', function () {
    app()->bind('filament.panels.admin', fn () => new class
    {
        public function getPage(string $slug): object
        {
            return $slug === 'invoice' ? new ShowInvoice : abort(404);
        }
    });

    foreach (['invoice', 'gone'] as $slug) {
        Route::get("/admin/{$slug}", 'Filament\Http\PageController@__invoke')->defaults('filamentPanel', 'admin')->defaults('filamentPage', $slug);
    }

    expect(fbResolve('http://localhost/admin/invoice')['handler'])->toBe([
        'kind' => 'filament',
        'class' => ShowInvoice::class,
        'file' => 'tests/Fixtures/Context/ShowInvoice.php',
        'line' => (new ReflectionClass(ShowInvoice::class))->getStartLine(),
    ])->and(fbResolve('http://localhost/admin/gone'))->toBe(['path' => '/admin/gone', 'route' => ['uri' => 'admin/gone']]);
});

it('leaves an unnamed route without a name', function () {
    $page = fbResolve('http://localhost/ctx/invoice');
    expect(array_key_exists('name', $page['route']))->toBeFalse();
});

it('stores the path alone for an unknown path', function () {
    expect(fbResolve('http://localhost/ctx/nothing'))->toBe(['path' => '/ctx/nothing']);
});

it('ignores a fallback route', function () {
    Route::fallback([OrdersController::class, 'edit']);
    expect(fbResolve('http://localhost/ctx/nothing'))->toBe(['path' => '/ctx/nothing']);
});

it('returns null for a non-http scheme, a URL without a scheme, an empty or broken URL', function (?string $url) {
    expect(fbResolve($url))->toBeNull();
})->with([
    'ftp://localhost/ctx/invoice',
    '//localhost/ctx/invoice',
    'javascript:alert(1)',
    '',
    null,
    'http://',
]);

it('resolves a page whose scheme, host or port differ from the request\'s, as behind a proxy', function () {
    $behindTls = Request::create('http://localhost/livewire/update', 'POST');
    $hostRewritten = Request::create('http://127.0.0.1:8000/livewire/update', 'POST');

    expect(fbResolve('https://localhost/ctx/invoice', $behindTls)['handler']['class'])->toBe(ShowInvoice::class)
        ->and(fbResolve('https://APP.test/ctx/invoice', $hostRewritten)['handler']['class'])->toBe(ShowInvoice::class)
        ->and(fbResolve('https://shop.localhost/ctx/domain', $hostRewritten)['handler']['class'])->toBe(OrdersController::class);
});

it('strips the base path of an app in a subdirectory', function () {
    $current = Request::create('http://localhost/shop/public/livewire/update', 'POST', server: [
        'SCRIPT_NAME' => '/shop/public/index.php', 'SCRIPT_FILENAME' => '/var/www/shop/public/index.php',
    ]);
    $page = fbResolve('http://localhost/shop/public/ctx/invoice', $current);
    expect($page['path'])->toBe('/ctx/invoice')->and($page['handler']['class'])->toBe(ShowInvoice::class);
});

it('honours a route domain', function () {
    $shop = Request::create('http://shop.localhost/livewire/update', 'POST');

    expect(fbResolve('http://shop.localhost/ctx/domain', $shop)['handler']['class'])->toBe(OrdersController::class)
        ->and(fbResolve('http://localhost/ctx/domain'))->toBe(['path' => '/ctx/domain']);
});

it('leaves the handler out when the class no longer exists', function () {
    $page = fbResolve('http://localhost/ctx/gone');
    expect($page)->toHaveKey('route')->and($page)->not->toHaveKey('handler');
});

it('leaves the handler out for the package\'s own page', function () {
    $page = fbResolve(route('feedback-board.page'));
    expect($page)->toHaveKey('route')->and($page)->not->toHaveKey('handler');
});

it('leaves the matched route unbound', function () {
    fbResolve('http://localhost/ctx/orders/15/edit');
    expect(Route::getRoutes()->getByName('ctx.orders.edit')->hasParameters())->toBeFalse();
});

it('leaves out the name Laravel generates for an unnamed route under the route cache', function () {
    $router = app('router');
    $router->getRoutes()->refreshNameLookups();
    $router->setCompiledRoutes($router->getRoutes()->compile());

    $unnamed = fbResolve('http://localhost/ctx/closure')['route'];
    $named = fbResolve('http://localhost/ctx/orders/15/edit')['route'];

    expect($unnamed)->toBe(['uri' => 'ctx/closure'])
        ->and($named)->toBe(['name' => 'ctx.orders.edit', 'uri' => 'ctx/orders/{order}/edit']);
});
