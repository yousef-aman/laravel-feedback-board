<?php

declare(strict_types=1);

// Writes resources/time/{language}.json, the words the React screens use for relative times, from the Carbon in
// vendor/. Run it when a language is added or Carbon's translations change: php scripts/time-tables.php

use Carbon\CarbonInterface;
use Carbon\CarbonInterval;
use Symfony\Contracts\Translation\TranslatorInterface;
use YousefAman\FeedbackBoard\Support\Time;

require __DIR__.'/../vendor/autoload.php';

const GROUPS = ['ago' => CarbonInterface::DIFF_RELATIVE_TO_NOW, 'span' => CarbonInterface::DIFF_ABSOLUTE];

/** Each unit and the highest count its table covers. */
const UNITS = ['year' => 99, 'month' => 59, 'week' => 59, 'day' => 59, 'hour' => 59, 'minute' => 59, 'second' => 59];

/** Plural rules repeat after a hundred, so the counts up to here show what a language does past a table's end. */
const LAST_COUNT = 199;

/** Carbon does not have these languages: Support\Time::ago() writes English for them. */
const NOT_IN_CARBON = ['lus'];

function stop(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

/** What Carbon writes for a count of one unit, with ":n" in place of the count. */
function pattern(TranslatorInterface $translator, int $syntax, string $unit, int $count): string
{
    $text = CarbonInterval::make("{$count} {$unit}")->setLocalTranslator($translator)->forHumans([
        'syntax' => $syntax,
        'parts' => 1,
        // Otherwise 45 days are "6 weeks".
        'skip' => $unit === 'day' ? ['week'] : [],
    ]);

    $pattern = preg_replace("/(?<!\d){$count}(?!\d)/", ':n', $text);

    // One and two may be words ("an hour", "two hours"). Any other count must be in the text, in these digits.
    if (preg_match('/\p{Nd}/u', $pattern) === 1 || ($count > 2 && ! str_contains($pattern, ':n'))) {
        stop("{$translator->getLocale()}: the count {$count} was not found in \"{$text}\".");
    }

    return $pattern;
}

/** @return array{p: list<string>, i: string} */
function patterns(TranslatorInterface $translator, int $syntax, string $unit, int $covered): array
{
    $written = array_map(fn (int $count) => pattern($translator, $syntax, $unit, $count), range(1, LAST_COUNT));
    $later = array_splice($written, $covered);
    $patterns = array_values(array_unique($written));
    $indexes = implode('', array_map(fn (string $pattern) => array_search($pattern, $patterns, true), $written));

    // Counts past the end take the last digit: a repeated tail goes only where Carbon keeps to that pattern too.
    if (array_unique($later) === [end($written)]) {
        $indexes = rtrim($indexes, $indexes[-1]).$indexes[-1];
    }

    return ['p' => $patterns, 'i' => $indexes];
}

$english = Time::translator('en');
$tables = [];

foreach (glob(__DIR__.'/../resources/lang/*', GLOB_ONLYDIR) as $directory) {
    $language = basename($directory);
    $translator = Time::translator($language);

    foreach (in_array($language, ['en', ...NOT_IN_CARBON], true) ? [] : ['ago', ...array_keys(UNITS)] as $key) {
        if (CarbonInterval::getTranslationMessageWith($translator, $key) === CarbonInterval::getTranslationMessageWith($english, $key)) {
            stop("{$language}: Carbon has no \"{$key}\" in this language and writes English.");
        }
    }

    foreach (GROUPS as $group => $syntax) {
        foreach (UNITS as $unit => $covered) {
            $tables[$language][$group][$unit] = patterns($translator, $syntax, $unit, $covered);
        }
    }
}

foreach ($tables as $language => $table) {
    $path = "resources/time/{$language}.json";
    $json = json_encode($table, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";

    if (file_put_contents(__DIR__."/../{$path}", $json) === false) {
        stop("Could not write {$path}.");
    }
}

echo count($tables).' tables written.'.PHP_EOL;
