<?php

use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Context\PageResolver;
use YousefAman\FeedbackBoard\Filament\Pages\MyFeedbackPage;
use YousefAman\FeedbackBoard\Tests\Filament\Fixtures\OrdersPage;

function fbResolveFilament(string $url): ?array
{
    return (new PageResolver(realpath(__DIR__.'/../..')))
        ->resolve($url, Request::create('http://localhost/livewire/update', 'POST'));
}

it('resolves a Filament page', function () {
    $handler = fbResolveFilament(OrdersPage::getUrl(panel: 'admin'))['handler'];

    expect($handler['kind'])->toBe('filament')
        ->and($handler['class'])->toBe(OrdersPage::class)
        ->and($handler['file'])->toBe('tests/Filament/Fixtures/OrdersPage.php');
});

it('leaves the handler out for the package\'s Filament pages', function () {
    $page = fbResolveFilament(MyFeedbackPage::getUrl(panel: 'admin'));

    expect($page)->toHaveKey('route')->and($page)->not->toHaveKey('handler');
});
