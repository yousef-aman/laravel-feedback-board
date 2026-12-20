<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use Illuminate\Http\Request;

final class ReportPin
{
    public const ATTRIBUTE = 'feedback-board.pin';

    private const KEYS = ['guard', 'locale', 'signature'];

    /** @return array{guard: string, locale: string, signature: string} */
    public static function query(string $guard, string $locale): array
    {
        return ['guard' => $guard, 'locale' => $locale, 'signature' => self::sign($guard, $locale)];
    }

    /**
     * The verified pin of this request; null when it carries none of the three query keys.
     * Aborts 403 when any of them is present and the pin does not verify.
     *
     * @return array{guard: string, locale: string}|null
     */
    public static function verify(Request $request): ?array
    {
        $present = array_filter(self::KEYS, fn (string $key) => $request->query->has($key));

        if ($present === []) {
            return null;
        }

        $guard = $request->query('guard');
        $locale = $request->query('locale');
        $signature = $request->query('signature');

        abort_unless(
            is_string($guard) && is_string($locale) && is_string($signature)
                && hash_equals(self::sign($guard, $locale), $signature)
                && array_key_exists($guard, (array) config('auth.guards', []))
                && preg_match('/^[A-Za-z0-9_-]{1,35}$/', $locale) === 1,
            403,
        );

        return ['guard' => $guard, 'locale' => $locale];
    }

    /** @return array{guard: string, locale: string, signature: string}|array{} */
    public static function carry(Request $request): array
    {
        $pin = self::verify($request);

        return $pin === null ? [] : self::query($pin['guard'], $pin['locale']);
    }

    private static function sign(string $guard, string $locale): string
    {
        return hash_hmac('sha256', 'feedback-board.pin|'.$guard.'|'.$locale, (string) config('app.key'));
    }
}
