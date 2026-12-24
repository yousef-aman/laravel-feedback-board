<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

/** Forms, file names and headers can arrive in any encoding; databases and JSON take UTF-8 only. */
final class Utf8
{
    /** The validation rule for text a person typed. */
    public const RULE = 'regex:/^/u';

    /** For text nobody can correct: the broken bytes become question marks. */
    public static function clean(string $text): string
    {
        return mb_scrub($text, 'UTF-8');
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function cleanAll(array $values): array
    {
        array_walk_recursive($values, function (mixed &$value): void {
            $value = is_string($value) ? self::clean($value) : $value;
        });

        return $values;
    }
}
