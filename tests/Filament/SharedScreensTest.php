<?php

use Filament\Facades\Filament;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;
use YousefAman\FeedbackBoard\Filament\Pages\MyFeedbackPage;
use YousefAman\FeedbackBoard\Tests\Filament\FilamentTestUser;

beforeEach(function () {
    config()->set('feedback-board.screens', 'shared');
    $this->actingAs(FilamentTestUser::create(['name' => 'Client']));
});

afterEach(fn () => Str::createRandomStringsNormally());

it('keeps the launcher of a panel page as it was', function () {
    Filament::getPanel('admin')->renderHook(PanelsRenderHook::BODY_END, fn () => Blade::render('<x-feedback-board::launcher />'));

    expect($this->get(MyFeedbackPage::getUrl())->assertOk()->getContent())
        ->toContain('class="fb-launcher"')
        ->toContain('wire:submit="submit"')
        ->not->toContain('feedback-board-button');
});

it('prints the same launcher inside a panel whatever the setting', function () {
    Str::createRandomStringsUsing(fn () => 'same');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $before = view()->file(__DIR__.'/../Fixtures/published-views/components/launcher.blade.php')->render();
    app('livewire')->flushState();

    expect(view('feedback-board::components.launcher')->render())->toBe($before)->toContain('wire:submit="submit"');
});

it('prints the shared launcher on the other pages of an app with panels', function () {
    Filament::setCurrentPanel(null);

    expect(Blade::render('<x-feedback-board::launcher />'))->toContain('<feedback-board-button ')->not->toContain('wire:');
});
