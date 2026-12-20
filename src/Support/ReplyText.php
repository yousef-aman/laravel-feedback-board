<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

final class ReplyText
{
    public static function clean(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }

    public static function problem(string $text): ?string
    {
        $text = trim($text);
        if ($text === '') {
            return 'The reply is empty.';
        }

        $max = (int) config('feedback-board.mcp.reply_max_chars', 2000);
        if (mb_strlen($text) > $max) {
            return "The reply is too long: at most {$max} characters.";
        }

        if (preg_match('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $text) === 1) {
            return 'The reply must be plain text without direction control characters.';
        }

        return self::hasOutsideLink($text)
            ? 'The reply must not contain links or addresses outside this app.'
            : null;
    }

    private static function hasOutsideLink(string $text): bool
    {
        $pieces = preg_split('/[\s\[\]()<>{}"\'`|,;!?،؛؟«»“”]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($pieces as $piece) {
            $piece = trim($piece, '.:*_~-/\\');
            if ($piece !== '' && self::pieceIsOutside($piece)) {
                return true;
            }
        }

        return false;
    }

    private static function pieceIsOutside(string $piece): bool
    {
        if (preg_match('/[a-z][a-z0-9+.\-]*:\/\/.*/i', $piece, $url) === 1) {
            return ! self::isAppUrl($url[0]);
        }

        // "Note:evil.com" must not hide an address behind a colon.
        foreach (explode(':', $piece) as $part) {
            if (self::looksLikeAddress($part)) {
                return true;
            }
        }

        return false;
    }

    private static function looksLikeAddress(string $part): bool
    {
        $part = trim($part, '.:*_~-/\\');

        return str_starts_with(strtolower($part), 'www.')
            || preg_match('/@[\p{L}\p{N}\-]+\.[\p{L}\p{N}]/u', $part) === 1
            || preg_match('/^[\p{L}\p{N}\-]+(\.[\p{L}\p{N}\-]+)*\.([a-z]{2,}|[A-Z]{2,})(\/.*)?$/u', $part) === 1;
    }

    private static function isAppUrl(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && $host !== ''
            && strtolower($parts['host'] ?? '') === $host
            && ! isset($parts['port']) && ! isset($parts['user']) && ! isset($parts['pass']);
    }
}
