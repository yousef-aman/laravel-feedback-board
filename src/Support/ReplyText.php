<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

final class ReplyText
{
    private const EDGE = '.:*_~-/\\';

    private const URL_TAIL = '.,:;!?)]}>"\'`*_~»”،؛؟';

    private const SCHEMES = 'javascript|data|vbscript|file|tel|sms|mailto|callto|intent|whatsapp|tg|skype';

    private const JOINERS = ["\u{200B}", "\u{200C}", "\u{200D}"];

    public static function clean(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }

    public static function problem(string $text): ?string
    {
        $text = trim($text);
        // Persian, Hindi, Khmer and many emoji are written with these; any other invisible character is refused.
        $visible = trim(str_replace(self::JOINERS, '', $text));
        if ($visible === '') {
            return 'The reply is empty.';
        }

        $max = (int) config('feedback-board.mcp.reply_max_chars', 2000);
        if (mb_strlen($text) > $max) {
            return "The reply is too long: at most {$max} characters.";
        }

        if (preg_match('/\p{Cf}/u', $visible) === 1) {
            return 'The reply must be plain text without direction control characters.';
        }

        // Checked both ways: a joiner can hide an address, or make another host look like the app's.
        return self::hasOutsideLink(self::normalise($text)) || self::hasOutsideLink(self::normalise($visible))
            ? 'The reply must not contain links or addresses outside this app.'
            : null;
    }

    private static function normalise(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text;
        }

        return strtr($text, ["\u{3002}" => '.', "\u{FF0E}" => '.', "\u{FF61}" => '.', "\u{06D4}" => '.', "\u{FF1A}" => ':']);
    }

    private static function hasOutsideLink(string $text): bool
    {
        foreach (preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            if (preg_match_all('/[a-z][a-z0-9+.\-]*:\/\/\S*/iu', $token, $urls) > 0) {
                foreach ($urls[0] as $url) {
                    if (! self::isAppUrl(rtrim($url, self::URL_TAIL))) {
                        return true;
                    }
                }
                $token = str_replace($urls[0], ' ', $token);
            }

            $pieces = preg_split('/[\s\[\]()<>{}"\'`|,;!?،؛؟«»“”]+/u', $token, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($pieces as $piece) {
                if (self::pieceIsOutside($piece)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function pieceIsOutside(string $piece): bool
    {
        if (preg_match('/(?:^|[^\p{L}\p{N}])(?:'.self::SCHEMES.'):\S/iu', $piece) === 1) {
            return true;
        }

        // "Note:evil.com" must not hide an address behind a colon.
        foreach (explode(':', $piece) as $part) {
            if (self::looksLikeAddress(trim($part, self::EDGE))) {
                return true;
            }
        }

        return false;
    }

    private static function looksLikeAddress(string $part): bool
    {
        $label = '[\p{L}\p{N}\p{M}\-]+';

        return str_starts_with(strtolower($part), 'www.')
            || preg_match('/@[\p{L}\p{N}\-]+\.[\p{L}\p{N}]/u', $part) === 1
            || preg_match('/^\d{1,3}(\.\d{1,3}){3}(\/.*)?$/', $part) === 1
            || preg_match('/^'.$label.'(\.'.$label.')*\.([\p{L}\p{M}]{2,}|xn--[a-z0-9\-]+)(\/.*)?$/iu', $part) === 1;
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
