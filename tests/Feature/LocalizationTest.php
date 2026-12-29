<?php

use Illuminate\Support\{Arr, Str};
use YousefAman\FeedbackBoard\Support\Time;

it('serves Arabic strings and RTL direction', function () {
    app()->setLocale('ar');
    expect(__('feedback-board::feedback-board.dir'))->toBe('rtl')
        ->and(__('feedback-board::feedback-board.status.resolved'))->not->toBe('feedback-board::feedback-board.status.resolved');
});

it('defines the same translation keys in English and Arabic', function () {
    $flatten = function (array $lines, string $prefix = '') use (&$flatten): array {
        $keys = [];

        foreach ($lines as $key => $value) {
            $keys = is_array($value)
                ? [...$keys, ...$flatten($value, $prefix.$key.'.')]
                : [...$keys, $prefix.$key];
        }

        return $keys;
    };

    $en = $flatten(require __DIR__.'/../../resources/lang/en/feedback-board.php');
    $ar = $flatten(require __DIR__.'/../../resources/lang/ar/feedback-board.php');
    sort($en);
    sort($ar);

    expect($ar)->toBe($en)
        ->and($en)->toContain('close', 'form.attachments_hint', 'board.empty_column', 'role.ai', 'activity.assigned');
});

it('has only English keys, non-empty texts and the same placeholders', function (string $code) {
    $load = fn (string $code) => require __DIR__."/../../resources/lang/{$code}/feedback-board.php";
    // Not the colon inside a word ("URL:ssa"), and with whatever is glued to its end (":count2").
    $placeholder = '/(?<![\p{Latin}\d]|\p{Latin}\p{M}):[a-z_][\p{Latin}\d_]*/u';
    $marks = fn (string $text) => Str::matchAll($placeholder, $text)->unique()->sort()->values()->all();

    expect($load($code))->toBeArray();

    $en = Arr::dot($load('en'));
    $texts = Arr::dot($load($code));

    expect(array_diff_key($texts, $en))->toBe([]);

    foreach ($texts as $key => $text) {
        expect($text)->toBeString($key)
            ->and(preg_replace('/[\s\p{Z}\p{C}]+/u', '', $text) === '')->toBeFalse($key.' is empty')
            ->and($marks($text))->toBe($marks($en[$key]), $key);
    }

    expect($texts['dir'])->toBe(in_array($code, ['ar', 'ckb', 'fa', 'he', 'ku', 'ur'], true) ? 'rtl' : 'ltr');
})->with(fn () => array_diff(array_map('basename', glob(__DIR__.'/../../resources/lang/*', GLOB_ONLYDIR)), ['en']));

it('ships every language Filament ships', function () {
    $codes = explode(' ', 'am ar az bg bn bs ca ckb cs cy da de el en es et eu fa fi fil fr he hi hr hu hy id it ja ka km ko ku lt lus lv mk mn ms my nb ne nl pl pt pt_BR ro ru sk sl sq sr_Cyrl sr_Latn sv sw tg th tr uk ur uz vi zh_CN zh_HK zh_TW');

    expect($codes)->toHaveCount(65);

    foreach ($codes as $code) {
        expect(__DIR__."/../../resources/lang/{$code}/feedback-board.php")->toBeFile();
    }
});

it('writes a day with the digits 0 to 9 in every language', function () {
    foreach (glob(__DIR__.'/../../resources/lang/*', GLOB_ONLYDIR) as $directory) {
        app()->setLocale(basename($directory));
        preg_match_all('/\p{Nd}+/u', Time::day('2026-03-05'), $numbers);

        expect($numbers[0])->toContain('5', '2026')->and(implode('', $numbers[0]))->toMatch('/^[0-9]+$/D', basename($directory));
    }

    app()->setLocale('fa');
    expect(Time::day('2026-03-05'))->toBe('5 مارس 2026')->and(Time::day('2026-13-05'))->toBeNull();
});
