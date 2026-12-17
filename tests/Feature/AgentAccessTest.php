<?php

use Illuminate\Support\Facades\Route;

it('registers no MCP route while the server is off', function () {
    expect(Route::has('feedback-board.mcp'))->toBeFalse();
});

it('shows no Connect button while the server is off', function () {
    config()->set('feedback-board.authorization.developer_resolver', fn () => true);
    $dev = \YousefAman\FeedbackBoard\Tests\TestUser::create(['name' => 'Dev', 'email' => 'd@x.com']);

    $html = \Livewire\Livewire::actingAs($dev)->test(\YousefAman\FeedbackBoard\Livewire\FeedbackKanban::class)->html();

    expect($html)->not->toContain(__('feedback-board::feedback-board.agents.connect'));
});
