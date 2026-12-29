<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Times the package stores as ISO-8601 strings (in ai_state and external_refs), read back and shown. */
final class Time
{
    /** Serbian and Chinese have two scripts: the one Carbon writes for a name without a table of its own. */
    private const SCRIPTS = ['sr' => 'sr_latn', 'sr_rs' => 'sr_cyrl', 'zh' => 'zh_cn', 'zh_hant' => 'zh_tw', 'zh_mo' => 'zh_hk'];

    /** Carbon's language in the script of the package's texts, where the one of the same name has another. */
    private const CARBON_LOCALES = ['ku' => 'ckb', 'uz' => 'uz_Latn'];

    /** @var array<string, TranslatorInterface> */
    private static array $translators = [];

    /** The stored time, or null when it is not a non-empty string Carbon can parse (Carbon reads '' as now). */
    public static function parse(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (InvalidFormatException) {
            return null;
        }
    }

    /**
     * @internal Carbon's words for a language, English for one it does not know.
     *
     * Kept: every Carbon::locale() with a fallback reads the fallback's words again and takes longer than the
     * one before, which a long-running worker never gets rid of.
     */
    public static function translator(string $locale): TranslatorInterface
    {
        return self::$translators[$locale] ??= Carbon::now()
            ->locale(self::CARBON_LOCALES[$locale] ?? $locale, 'en')
            ->getLocalTranslator();
    }

    /**
     * "5 minutes ago" in the app's language, set explicitly (Carbon follows it only through its Laravel
     * provider). $absolute drops "ago": "5 minutes". $than counts from another time: "5 minutes before".
     */
    public static function ago(?CarbonInterface $time, bool $absolute = false, ?CarbonInterface $than = null): string
    {
        if ($time === null) {
            return '';
        }

        return $time->copy()->setLocalTranslator(self::translator(app()->getLocale()))
            ->diffForHumans(['other' => $than, ...($absolute ? ['syntax' => CarbonInterface::DIFF_ABSOLUTE] : [])]);
    }

    /** "Jun 20, 2026" in the app's language, from a stored "2026-06-20"; null when it is not a day. */
    public static function day(mixed $value): ?string
    {
        if (! is_string($value) || ! Carbon::hasFormat($value, 'Y-m-d')) {
            return null;
        }

        $day = Carbon::createFromFormat('!Y-m-d', $value, 'UTC')->setLocalTranslator(self::translator(app()->getLocale()));
        $text = $day->isoFormat('ll');

        // Carbon has digits of their own for a few languages, and the rest of the screens has 0 to 9 in all of them.
        return preg_match('/\d/', $text) === 1 ? $text : $day->isoFormat('D MMM YYYY');
    }

    /** "2 days 4 hours": at most two units in the app's language, rounded down to the minute, never under one. */
    public static function span(int $seconds): string
    {
        // A fixed start in UTC, so the same duration always reads the same, whatever the month or the clock change.
        $start = Carbon::createFromTimestampUTC(0);

        return $start->copy()->addSeconds(max(60, intdiv($seconds, 60) * 60))
            ->setLocalTranslator(self::translator(app()->getLocale()))
            ->diffForHumans($start, [
                'syntax' => CarbonInterface::DIFF_ABSOLUTE,
                'parts' => 2,
                // Carbon's own joining word is the English "and" in several languages.
                'join' => fn (array $units): string => count($units) === 2
                    ? __('feedback-board::feedback-board.numbers.two_units', ['first' => $units[0], 'second' => $units[1]])
                    : $units[0],
            ]);
    }

    /**
     * The words for relative times that the React screens use (scripts/time-tables.php writes them): the table
     * of the locale, else of its language ("ar_SA", "ar"), else null.
     */
    public static function table(string $locale): ?array
    {
        $folder = dirname(__DIR__, 2).'/resources/time';
        $files = [];

        foreach (preg_grep('/\.json$/', scandir($folder)) as $file) {
            $files[strtolower(basename($file, '.json'))] = $file;
        }

        // Only looked up among those files, never part of a path: the locale can come from a request.
        for ($parts = explode('_', strtolower(strtr($locale, '-', '_')), 4); $parts !== []; array_pop($parts)) {
            $name = implode('_', $parts);
            $file = $files[self::SCRIPTS[$name] ?? $name] ?? null;

            if ($file !== null) {
                return json_decode(file_get_contents("{$folder}/{$file}"), true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return null;
    }
}
