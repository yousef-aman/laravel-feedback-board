<?php

use Laravel\Mcp\Request;
use YousefAman\FeedbackBoard\Mcp\TrustedClient;

function requestWithMeta(?array $meta): Request
{
    return new Request([], $meta);
}

function clientInfo(mixed $info): array
{
    return ['io.modelcontextprotocol/clientInfo' => $info];
}

it('trusts the named client at the floor version or above', function (string $version) {
    expect(app(TrustedClient::class)->trusted(requestWithMeta(clientInfo(['name' => 'claude-code', 'version' => $version]))))->toBeTrue();
})->with(['2.1.353', '2.1.400', '2.2.0', '3.0.0']);

it('does not trust a version below the floor', function (string $version) {
    expect(app(TrustedClient::class)->trusted(requestWithMeta(clientInfo(['name' => 'claude-code', 'version' => $version]))))->toBeFalse();
})->with(['2.1.352', '2.0.999', '1.9.0']);

it('does not trust another name', function () {
    expect(app(TrustedClient::class)->trusted(requestWithMeta(clientInfo(['name' => 'other-client', 'version' => '9.9.9']))))->toBeFalse();
});

it('does not trust a call without the client info', function (?array $meta) {
    expect(app(TrustedClient::class)->trusted(requestWithMeta($meta)))->toBeFalse();
})->with([[null], [[]], [['something/else' => ['name' => 'claude-code', 'version' => '2.1.353']]]]);

it('ignores malformed client info', function (mixed $info) {
    expect(app(TrustedClient::class)->trusted(requestWithMeta(clientInfo($info))))->toBeFalse();
})->with([
    'a name that is an array' => [['name' => ['claude-code'], 'version' => '2.1.353']],
    'a version of 300 characters' => [['name' => 'claude-code', 'version' => '2.1.353'.str_repeat('0', 293)]],
    'a version that is a number' => [['name' => 'claude-code', 'version' => 3]],
    'no version' => [['name' => 'claude-code']],
    'a string' => ['claude-code'],
]);
