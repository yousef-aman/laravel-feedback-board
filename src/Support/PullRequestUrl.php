<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

final class PullRequestUrl
{
    public const MAX = 2048;

    /** https only, a real host, no userinfo, at most MAX characters; null when unsafe. */
    public static function safe(mixed $value): ?string
    {
        if (! is_string($value) || $value === '' || strlen($value) > self::MAX) {
            return null;
        }
        $parts = parse_url($value);
        if ($parts === false) {
            return null;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? '';
        if ($scheme !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $value;
    }
}
