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
    'Done.Then retry', 'تم.جرب', 'evil.Com', 'Evil.Com/x', 'пример.рф', 'مثال.السعودية', 'xn--e1afmkfd.xn--p1ai',
    "evil\u{3002}com", "evil\u{FF0E}com", "evil\u{FF61}com", "evil\u{06D4}com", '1.2.3.4', '1.2.3.4/x', '1.2.3.4:8080',
    'http://[::1]/x', 'javascript:alert(1)', 'data:text/html,x', 'tel:+966500000000', 'sms:123', 'JavaScript:alert(1)',
    "https\u{FF1A}//evil.test",
]);

it('accepts ordinary text', function (string $text) {
    expect(ReplyText::problem($text))->toBeNull();
})->with([
    'The save button is fixed. Try it now.', 'تم إصلاح زر الحفظ. جرّب الآن.', 'Fixed in v1.2', 'Files up to 10.5 MB work',
    'e.g. this one', 'Open https://shop.test/orders and try again.', "Line one\nLine two",
    'Open (https://shop.test/orders).', 'تم الإصلاح،جرّب الآن؟', 'Cost is 3.50, not 4.00', 'i.e. fixed',
    'Fixed in v1.2.3', 'Version 2.0.1 is out', 'Costs 3.50', 'see item 3.2.1.', 'U.S.A', 'a.m.', 'Note: done', 'Time:10:30',
    'تم إصلاح الزر. جرّب الآن، وإذا بقيت المشكلة أخبرنا؟',
]);

it('counts characters, not bytes', function () {
    config()->set('feedback-board.mcp.reply_max_chars', 2000);
    expect(ReplyText::problem(str_repeat('ب', 2000)))->toBeNull()
        ->and(ReplyText::problem(str_repeat('ب', 2001)))->toBe('The reply is too long: at most 2000 characters.');
});

it('refuses direction control characters', function (string $char) {
    expect(ReplyText::problem("fixed {$char}moc.live"))->toBe('The reply must be plain text without direction control characters.');
})->with(["\u{202E}", "\u{202A}", "\u{2066}", "\u{2069}", "\u{200B}", "\u{00AD}", "\u{2060}", "\u{FEFF}", "\u{200D}"]);

it('refuses an empty reply', fn () => expect(ReplyText::problem("  \n "))->toBe('The reply is empty.'));

it('trims and normalises line endings', function () {
    expect(ReplyText::clean("  a\r\nb\rc \n"))->toBe("a\nb\nc");
});

it('refuses a zero-width character hiding a domain', function (string $text) {
    expect(ReplyText::problem($text))->toBe('The reply must be plain text without direction control characters.');
})->with(["evil\u{200B}.com", "evil.\u{200B}com", "evil\u{00AD}.com", "evil.\u{2060}com", "evil.\u{FEFF}com", "evil.\u{200D}com"]);
