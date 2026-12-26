<?php

use YousefAman\FeedbackBoard\Support\Time;

function timeTableOf(string $language): array
{
    return json_decode(file_get_contents(__DIR__."/../../resources/time/{$language}.json"), true, flags: JSON_THROW_ON_ERROR);
}

/** As a screen reads it: a count past the end of "i" takes its last digit. */
function timeText(array $patterns, int $count): string
{
    $index = $patterns['i'][min($count, strlen($patterns['i'])) - 1];

    return str_replace(':n', (string) $count, $patterns['p'][(int) $index]);
}

it('has one table for every language of the package', function () {
    $languages = array_map('basename', glob(__DIR__.'/../../resources/lang/*', GLOB_ONLYDIR));

    expect(glob(__DIR__.'/../../resources/time/*'))
        ->toEqualCanonicalizing(array_map(fn (string $code) => __DIR__."/../../resources/time/{$code}.json", $languages));
});

it('has words for every count of every unit', function (string $language) {
    $table = timeTableOf($language);

    expect(array_keys($table))->toBe(['ago', 'span']);

    foreach ($table as $group => $units) {
        expect(array_keys($units))->toBe(['year', 'month', 'week', 'day', 'hour', 'minute', 'second'], $group);

        foreach ($units as $unit => $patterns) {
            // Three is the first count that is never a word ("an hour", "two hours").
            $silent = array_filter(range(1, $unit === 'year' ? 99 : 59), fn (int $count) => $count < 3
                ? trim(timeText($patterns, $count)) === ''
                : ! str_contains(timeText($patterns, $count), (string) $count));

            // The digits in use are exactly the places of the patterns.
            expect(count_chars($patterns['i'], 3))->toBe(implode('', array_keys($patterns['p'])), "{$group}.{$unit}")
                ->and($silent)->toBe([], "{$group}.{$unit}");
        }
    }
})->with(fn () => array_map('basename', glob(__DIR__.'/../../resources/lang/*', GLOB_ONLYDIR)));

// Literal texts: Carbon's translations change between the versions the package supports.
it('gives the sentences Carbon writes', function (string $language, string $unit, array $ago, array $span) {
    $table = timeTableOf($language);
    $texts = fn (string $group) => array_map(fn (int $count) => timeText($table[$group][$unit], $count), [1, 2, 3, 5, 11, 21]);

    expect($texts('ago'))->toBe($ago)
        ->and($texts('span'))->toBe($span);
})->with([
    'English' => ['en', 'minute',
        ['1 minute ago', '2 minutes ago', '3 minutes ago', '5 minutes ago', '11 minutes ago', '21 minutes ago'],
        ['1 minute', '2 minutes', '3 minutes', '5 minutes', '11 minutes', '21 minutes'],
    ],
    'Arabic, one and two without a number' => ['ar', 'hour',
        ['منذ ساعة', 'منذ ساعتين', 'منذ 3 ساعات', 'منذ 5 ساعات', 'منذ 11 ساعة', 'منذ 21 ساعة'],
        ['ساعة', 'ساعتين', '3 ساعات', '5 ساعات', '11 ساعة', '21 ساعة'],
    ],
    'Russian, 21 as 1' => ['ru', 'minute',
        ['1 минуту назад', '2 минуты назад', '3 минуты назад', '5 минут назад', '11 минут назад', '21 минуту назад'],
        ['1 минута', '2 минуты', '3 минуты', '5 минут', '11 минут', '21 минута'],
    ],
    'Polish, 21 as 5' => ['pl', 'hour',
        ['1 godzina temu', '2 godziny temu', '3 godziny temu', '5 godzin temu', '11 godzin temu', '21 godzin temu'],
        ['1 godzina', '2 godziny', '3 godziny', '5 godzin', '11 godzin', '21 godzin'],
    ],
    'Central Kurdish' => ['ckb', 'minute',
        ['پێش خولەکێک', 'پێش دوو خولەک', 'پێش 3 خولەک', 'پێش 5 خولەک', 'پێش 11 خولەک', 'پێش 21 خولەک'],
        ['خولەکێک', 'دوو خولەک', '3 خولەک', '5 خولەک', '11 خولەک', '21 خولەک'],
    ],
    'Burmese' => ['my', 'day',
        ['လွန်ခဲ့သော 1 ရက် က', 'လွန်ခဲ့သော 2 ရက် က', 'လွန်ခဲ့သော 3 ရက် က', 'လွန်ခဲ့သော 5 ရက် က', 'လွန်ခဲ့သော 11 ရက် က', 'လွန်ခဲ့သော 21 ရက် က'],
        ['1 ရက်', '2 ရက်', '3 ရက်', '5 ရက်', '11 ရက်', '21 ရက်'],
    ],
    'Mizo, which Carbon does not have: English' => ['lus', 'year',
        ['1 year ago', '2 years ago', '3 years ago', '5 years ago', '11 years ago', '21 years ago'],
        ['1 year', '2 years', '3 years', '5 years', '11 years', '21 years'],
    ],
]);

it('finds the table of a locale', function (string $locale, string $language) {
    expect(Time::table($locale))->toBe(timeTableOf($language));
})->with([
    'its own name' => ['pt_BR', 'pt_BR'],
    'a dash' => ['pt-BR', 'pt_BR'],
    'another case' => ['PT-br', 'pt_BR'],
    'a script in another case' => ['sr_CYRL', 'sr_Cyrl'],
    'a region without a table' => ['ar_SA', 'ar'],
    'a dash and a region without a table' => ['en-GB', 'en'],
    'a script and a region' => ['sr-Cyrl-RS', 'sr_Cyrl'],
    'Serbian, in Latin letters as in Carbon' => ['sr', 'sr_Latn'],
    'Serbian of Serbia, in Cyrillic letters as in Carbon' => ['sr_RS', 'sr_Cyrl'],
    'Chinese, simplified as in Carbon' => ['zh', 'zh_CN'],
    'traditional Chinese' => ['zh-Hant', 'zh_TW'],
    'Chinese of Macau' => ['zh_MO', 'zh_HK'],
]);

it('has no table for a locale it does not know, nor for a path', function (string $locale) {
    expect(Time::table($locale))->toBeNull();
})->with(['xx', 'xx_YY', '', '_', '.', '..', '../../composer', '../lang/ar/feedback-board', 'ar.json', "ar\0", '/etc/passwd']);
