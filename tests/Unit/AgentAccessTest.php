<?php

use YousefAman\FeedbackBoard\Mcp\AgentAccess;

it('supports laravel/mcp 1.4 and later 1.x only', function (?string $version, bool $supported) {
    expect(AgentAccess::supports($version))->toBe($supported);
})->with([
    ['1.4.0.0', true], ['1.9.3.0', true], ['1.3.9.0', false], ['2.0.0.0', false],
    ['0.9.0.0', false], ['dev-main', false], [null, false],
]);

it('names the connection after the app', function (string $appName, string $expected) {
    config(['app.name' => $appName]);

    expect(AgentAccess::connectionName())->toBe($expected);
})->with([
    ['My Shop', 'feedback-my-shop'],
    ['متجر الرياض', 'feedback-mtgr-alryad'],
    ['', 'feedback-board'],
    ['!!!', 'feedback-board'],
]);
