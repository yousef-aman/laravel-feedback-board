<?php

use YousefAman\FeedbackBoard\Mcp\AgentAccess;

it('builds the URL the browser sees behind a TLS proxy', function () {
    config(['app.url' => 'https://app.test']);
    $this->get('http://app.test/anything');

    expect(AgentAccess::url())->toBe('https://app.test/feedback-board/mcp');
});

it('keeps the route URL when app.url is on another host', function () {
    config(['app.url' => 'https://other.test']);
    $this->get('http://app.test/anything');
    $route = route('feedback-board.mcp');

    expect($route)->toStartWith('http://app.test')
        ->and(AgentAccess::url())->toBe($route);
});

it('keeps the route URL when app.url is not https', function () {
    config(['app.url' => 'http://app.test']);
    $route = route('feedback-board.mcp');

    expect(AgentAccess::url())->toBe($route);
});
