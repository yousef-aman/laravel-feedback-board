<?php

use YousefAman\FeedbackBoard\Support\Time;

it('writes relative times in the script of the texts', function (string $locale, string $ago, string $span) {
    app()->setLocale($locale);

    expect(Time::ago(now()->subMinutes(5)))->toBe($ago)
        ->and(Time::span(7200))->toBe($span);
})->with([
    'Sorani, not the Latin Kurmanji of Carbon\'s ku' => ['ku', 'پێش 5 خولەک', 'دوو کاتژمێر'],
    'Uzbek, not the Cyrillic of Carbon\'s uz' => ['uz', '5 daqiqa avval', '2 soat'],
    'Mizo, which Carbon does not have: English' => ['lus', '5 minutes ago', '2 hours'],
]);

it('gives nothing for no time', function () {
    expect(Time::ago(null))->toBe('');
});

it('does not take longer with every relative time a worker writes', function () {
    app()->setLocale('ar');
    $start = microtime(true);

    foreach (range(1, 500) as $minutes) {
        Time::ago(now()->subMinutes($minutes));
    }

    // Loading Carbon's words again on each call took several seconds here.
    expect(microtime(true) - $start)->toBeLessThan(1.0);
});
