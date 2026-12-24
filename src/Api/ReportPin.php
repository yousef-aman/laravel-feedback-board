<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\FeedbackBoard;

final class ReportPin
{
    public const ATTRIBUTE = 'feedback-board.pin';

    public const USER_ATTRIBUTE = 'feedback-board.pin-user';

    private const KEYS = ['guard', 'locale', 'user', 'signature'];

    /** @return array{guard: string, locale: string, user?: string, signature: string} */
    public static function query(string $guard, string $locale): array
    {
        $user = self::exists($guard) ? app(FeedbackBoard::class)->userOn($guard) : null;

        return self::signed($guard, $locale, $user === null ? null : self::digest($guard, $user, self::keys()[0]));
    }

    /**
     * The verified pin of this request; null when it carries none of the four query keys.
     * Aborts 403 when any of them is present and the pin does not verify.
     *
     * @return array{guard: string, locale: string, user: string|null}|null
     */
    public static function verify(Request $request): ?array
    {
        $present = array_filter(self::KEYS, fn (string $key) => $request->query->has($key));

        if ($present === []) {
            return null;
        }

        $guard = $request->query('guard');
        $locale = $request->query('locale');
        $user = $request->query('user');
        $signature = $request->query('signature');

        abort_unless(
            is_string($guard) && is_string($locale) && ($user === null || is_string($user)) && is_string($signature)
                && self::matches($signature, fn (string $key) => self::sign($guard, $locale, $user, $key))
                && self::exists($guard)
                && self::isLocale($locale),
            403,
        );

        return ['guard' => $guard, 'locale' => $locale, 'user' => $user];
    }

    /** @return array{guard: string, locale: string, user?: string, signature: string}|array{} */
    public static function carry(Request $request): array
    {
        $pin = self::verify($request);

        return $pin === null ? [] : self::signed($pin['guard'], $pin['locale'], $pin['user']);
    }

    /** False when the page that sent this request was made for someone else; an older pin does not say. */
    public static function allows(Request $request, string $guard, Authenticatable $user): bool
    {
        $pinned = $request->attributes->get(self::USER_ATTRIBUTE);

        return $pinned === null || self::matches($pinned, fn (string $key) => self::digest($guard, $user, $key));
    }

    /** @return array{guard: string, user: string}|null whom this request acts for: its pin, or the person signed in on it */
    public static function of(Request $request): ?array
    {
        $guard = $request->attributes->get(self::ATTRIBUTE);
        $user = $request->attributes->get(self::USER_ATTRIBUTE);

        if (is_string($guard) && is_string($user)) {
            return ['guard' => $guard, 'user' => $user];
        }

        $person = app(FeedbackBoard::class)->resolveUser();

        return $person === null ? null : [
            'guard' => $person['guard'],
            'user' => self::digest($person['guard'], $person['user'], self::keys()[0]),
        ];
    }

    public static function isLocale(string $locale): bool
    {
        return preg_match('/^[A-Za-z0-9_@-]{1,35}$/D', $locale) === 1;
    }

    private static function exists(string $guard): bool
    {
        return array_key_exists($guard, (array) config('auth.guards', []));
    }

    private static function signed(string $guard, string $locale, ?string $user): array
    {
        return [
            'guard' => $guard,
            'locale' => $locale,
            ...($user === null ? [] : ['user' => $user]),
            'signature' => self::sign($guard, $locale, $user, self::keys()[0]),
        ];
    }

    private static function digest(string $guard, Authenticatable $user, #[\SensitiveParameter] string $key): string
    {
        return substr(hash_hmac('sha256', 'feedback-board.pin-user|'.$guard.'|'.$user->getAuthIdentifier(), $key), 0, 16);
    }

    private static function sign(string $guard, string $locale, ?string $user, #[\SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', 'feedback-board.pin|'.$guard.'|'.$locale.($user === null ? '' : '|'.$user), $key);
    }

    /** @param  Closure(string): string  $hash  given a key */
    private static function matches(string $given, Closure $hash): bool
    {
        foreach (self::keys() as $key) {
            if (hash_equals($hash($key), $given)) {
                return true;
            }
        }

        return false;
    }

    /** @return non-empty-list<string> the current key first; a page opened before a rotation was signed with an older one */
    private static function keys(): array
    {
        $previous = array_filter((array) config('app.previous_keys', []), fn (mixed $key) => is_string($key) && $key !== '');

        return [(string) config('app.key'), ...array_values($previous)];
    }
}
