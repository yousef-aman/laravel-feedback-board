<?php

use Filament\FilamentServiceProvider;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\View;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\FeedbackBoardServiceProvider;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Tests\TestUser;

// Filament's React panels have a provider of this name too, but no facade and no panel manager.
beforeEach(function () {
    (fn () => $this->loadedProviders[FilamentServiceProvider::class] = true)->call($this->app);

    config()->set('feedback-board.screens', 'shared');
    config()->set('feedback-board.authorization.developer_resolver', fn ($user) => $user->name === 'Dev');
    $this->actingAs($this->developer = TestUser::create(['name' => 'Dev', 'email' => 'dev@x.com']));
});

it('serves the package\'s pages and its API', function (string $route) {
    $this->get(route($route))->assertOk();
})->with(['feedback-board.page', 'feedback-board.board.page', 'feedback-board.api.v1.config']);

it('prints the shared launcher', function () {
    expect(Blade::render('<x-feedback-board::launcher />'))->toContain('<feedback-board-button ')->not->toContain('wire:');
});

it('links notifications to the standalone pages', function () {
    Exceptions::fake();
    $item = FeedbackItem::factory()->for($this->developer, 'reporter')->create();

    expect(FeedbackBoard::reportUrl($item, 'reporter'))->toBe('http://localhost/feedback-board/feedback?report='.$item->id)
        ->and(FeedbackBoard::reportUrl($item, 'developer'))->toBe('http://localhost/feedback-board/feedback/board?report='.$item->id);
    Exceptions::assertNothingReported();
});

it('leaves out the views made for Filament 4 and 5', function () {
    $this->app->register(FeedbackBoardServiceProvider::class, force: true);

    expect(View::getFinder()->getHints()['feedback-board'])->each->not->toEndWith('views-filament');
});
