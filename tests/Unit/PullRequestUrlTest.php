<?php

use YousefAman\FeedbackBoard\Support\PullRequestUrl;

it('keeps an https address with a host', function () {
    expect(PullRequestUrl::safe('https://github.com/o/r/pull/5'))->toBe('https://github.com/o/r/pull/5');
});

it('drops anything unsafe', function (mixed $bad) {
    expect(PullRequestUrl::safe($bad))->toBeNull();
})->with(['https://github.com@evil.com/x', 'http://github.com/o/r', 'javascript:alert(1)', 'ftp://h/x', 'https:///path', '', null, 42, [['https://a.b/c']]]);

it('caps the length at 2048 characters', function () {
    $base = 'https://github.com/acme/app/pull/';

    expect(PullRequestUrl::safe($base.str_repeat('1', 2048 - strlen($base))))->not->toBeNull()
        ->and(PullRequestUrl::safe($base.str_repeat('1', 2049 - strlen($base))))->toBeNull();
});
