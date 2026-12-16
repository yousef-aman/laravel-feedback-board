<?php

use Livewire\Livewire;
use YousefAman\FeedbackBoard\Livewire\FeedbackDetail;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(function () {
    config()->set('feedback-board.authorization.developer_resolver', fn ($u) => $u->name === 'Dev');
    $this->travelTo('2026-12-16 10:26:03');
    $this->developer = TestUser::create(['name' => 'Dev', 'email' => 'd@x.com']);
});

function fbContextItem(array $override = [], array $meta = []): FeedbackItem
{
    $context = array_replace_recursive([
        'v' => 1,
        'page' => [
            'path' => '/admin/orders/15/edit',
            'route' => ['name' => 'ctx.orders.edit', 'uri' => 'admin/orders/{record}/edit'],
            'handler' => ['kind' => 'filament', 'class' => 'App\\Marker\\EditOrder', 'file' => 'app/Marker/EditOrder.php', 'line' => 12],
        ],
        'app' => ['version' => '3f2a9c1', 'environment' => 'production'],
        'errors' => [[
            'at' => '2026-12-16T10:21:03+00:00',
            'class' => 'TypeError',
            'message' => '<b>CTX-ERR</b> total()',
            'file' => 'app/Marker/OrderService.php',
            'line' => 88,
            'frames' => [['file' => 'app/Marker/OrderService.php', 'line' => 88, 'call' => 'App\\Marker\\OrderService->total']],
        ]],
    ], $override);

    return FeedbackItem::factory()->create([
        'meta' => $meta + ['context' => $context],
        'created_at' => '2026-12-16 10:26:03',
    ]);
}

it('shows the route, the code location and the app version', function () {
    Livewire::actingAs($this->developer)->test(FeedbackDetail::class, ['item' => fbContextItem()])
        ->assertSee('ctx.orders.edit')->assertSee('app/Marker/EditOrder.php:12')->assertSee('3f2a9c1');
});

it('shows the class alone when the handler has no file', function () {
    $item = fbContextItem();
    $meta = $item->meta;
    $meta['context']['page']['handler'] = ['kind' => 'controller', 'class' => 'App\\X', 'method' => 'show'];
    $item->update(['meta' => $meta]);

    Livewire::actingAs($this->developer)->test(FeedbackDetail::class, ['item' => $item->fresh()])
        ->assertSee('App\\X@show')->assertDontSee('app/Marker/EditOrder.php');
});

it('lists the errors, escaped', function () {
    Livewire::actingAs($this->developer)->test(FeedbackDetail::class, ['item' => fbContextItem()])
        ->assertSee('Server errors (1)')->assertSee('TypeError')->assertSee('app/Marker/OrderService.php:88')
        ->assertSee('5 minutes before')
        ->assertSee('&lt;b&gt;CTX-ERR&lt;/b&gt;', false)->assertDontSee('<b>CTX-ERR</b>', false);
});

it('shows no errors block without errors', function () {
    $item = fbContextItem();
    $meta = $item->meta;
    unset($meta['context']['errors']);
    $item->update(['meta' => $meta]);

    Livewire::actingAs($this->developer)->test(FeedbackDetail::class, ['item' => $item->fresh()])
        ->assertSee('ctx.orders.edit')->assertDontSee('Server errors');
});

it('shows the old rows for a report without context', function () {
    $item = FeedbackItem::factory()->create(['meta' => ['url' => 'https://x.test/a', 'user_agent' => 'UA-Marker', 'locale' => 'en']]);

    Livewire::actingAs($this->developer)->test(FeedbackDetail::class, ['item' => $item])
        ->assertSee('https://x.test/a')->assertSee('UA-Marker')
        ->assertDontSee('Route')->assertDontSee('App version')->assertDontSee('Server errors');
});

it('survives a malformed context', function () {
    $item = FeedbackItem::factory()->create(['meta' => ['context' => ['errors' => ['x', ['no' => 'class']], 'page' => 'y']]]);

    Livewire::actingAs($this->developer)->test(FeedbackDetail::class, ['item' => $item])
        ->assertOk()->assertDontSee('Server errors');
});

it('labels the rows in Arabic', function () {
    app()->setLocale('ar');

    Livewire::actingAs($this->developer)->test(FeedbackDetail::class, ['item' => fbContextItem()])
        ->assertSee('أخطاء الخادم (1)')->assertSee('المسار')->assertSee('نسخة التطبيق');
});
