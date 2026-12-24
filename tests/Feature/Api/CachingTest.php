<?php

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\{RateLimiter, Route};
use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Http\Middleware\NoStore;
use YousefAman\FeedbackBoard\Tests\Support\ContractScenario;

function callAs(?string $person, string $method, string $path, array $body = []): TestResponse
{
    $scenario = ContractScenario::seed();
    if ($person !== null) {
        test()->actingAs($scenario->person($person), 'client');
    }

    return test()->call($method, "feedback-board/api/v1/{$path}", $body);
}

it('lets nobody keep an answer, whatever its status', function (int $status, array $call) {
    callAs(...$call)->assertStatus($status)->assertHeader('Cache-Control', 'no-store, private');
})->with([
    'a list' => [200, ['lena', 'GET', 'reports']],
    'a new reply' => [201, ['lena', 'POST', 'reports/8/replies', ['body' => 'Any news?']]],
    'a guest' => [401, [null, 'GET', 'reports']],
    'someone else' => [403, ['yara', 'GET', 'reports/8']],
    'a report that is not there' => [404, ['lena', 'GET', 'reports/999']],
    'a late answer' => [409, ['lena', 'POST', 'reports/8/answer', ['fixed' => '1', 'asked_at' => '2020-01-01T00:00:00+00:00']]],
    'an empty reply' => [422, ['lena', 'POST', 'reports/8/replies', ['body' => '']]],
]);

it('lets nobody keep the answer to one request too many', function () {
    RateLimiter::for('feedback-board-replies', fn () => Limit::perMinute(1)->by('test'));
    callAs('lena', 'POST', 'reports/8/replies', ['body' => 'Any news?'])->assertCreated();

    $this->call('POST', 'feedback-board/api/v1/reports/8/replies', ['body' => 'Any news?'])
        ->assertTooManyRequests()->assertHeader('Cache-Control', 'no-store, private');
});

it('covers every endpoint', function () {
    $routes = collect(Route::getRoutes()->getRoutesByName())->filter(fn ($route, $name) => str_starts_with($name, 'feedback-board.api.v1.'));

    expect($routes->count())->toBeGreaterThan(20)
        ->and($routes->reject(fn ($route) => in_array(NoStore::class, $route->gatherMiddleware(), true))->keys()->all())->toBe([]);
});
