<?php

use YousefAman\FeedbackBoard\Support\ReplyText;

beforeEach(fn () => config()->set('app.url', 'https://shop.test'));

it('refuses links and addresses outside the app', function (string $text) {
    expect(ReplyText::problem($text))->toBe('The reply must not contain links or addresses outside this app.');
})->with([
    'Open http://evil.test now', 'See https://evil.test/x', 'HTTPS://EVIL.TEST', 'go to www.evil.test',
    'visit evil.test/path', 'visit evil.com', '[here](https://evil.test)', 'mailto:a@b.co', 'write to a@b.co',
    'See https://evil.test.', 'See (https://evil.test)', 'https://shop.test:8443/x', 'https://admin.shop.test/x',
    'https://shop.test.evil.test/x', 'http://shop.test/orders', 'ftp://shop.test/file',
    'VISIT EVIL.COM', 'Note:evil.com', 'see <evil.test>', 'x=https://evil.test', 'https://user@shop.test/x',
    '//evil.test/x', 'see "evil.test", ok', 'زوروا evil.test،', 'see config.json',
]);

it('accepts ordinary text', function (string $text) {
    expect(ReplyText::problem($text))->toBeNull();
})->with([
    'The save button is fixed. Try it now.', 'تم إصلاح زر الحفظ. جرّب الآن.', 'Fixed in v1.2', 'Files up to 10.5 MB work',
    'e.g. this one', 'Open https://shop.test/orders and try again.', "Line one\nLine two",
    'Open (https://shop.test/orders).', 'Done.Then retry', 'تم الإصلاح،جرّب الآن؟', 'Cost is 3.50, not 4.00', 'i.e. fixed',
]);

it('counts characters, not bytes', function () {
    config()->set('feedback-board.mcp.reply_max_chars', 2000);
    expect(ReplyText::problem(str_repeat('ب', 2000)))->toBeNull()
        ->and(ReplyText::problem(str_repeat('ب', 2001)))->toBe('The reply is too long: at most 2000 characters.');
});

it('refuses direction control characters', function (string $char) {
    expect(ReplyText::problem("fixed {$char}moc.live"))->toBe('The reply must be plain text without direction control characters.');
})->with(["\u{202E}", "\u{202A}", "\u{2066}", "\u{2069}"]);

it('refuses an empty reply', fn () => expect(ReplyText::problem("  \n "))->toBe('The reply is empty.'));

it('trims and normalises line endings', function () {
    expect(ReplyText::clean("  a\r\nb\rc \n"))->toBe("a\nb\nc");
});
