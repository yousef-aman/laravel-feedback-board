<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use YousefAman\FeedbackBoard\FeedbackBoard;

/** Mail is sent inside the request, so an answer can be lost after the work is done: a repeat must not do it again. */
final class Once
{
    private const REMEMBER_SECONDS = 3600;

    private const WAIT_SECONDS = 10;

    // Longer than a request with a slow mail server takes: when it ends, a waiting repeat creates a second time.
    private const LEASE_SECONDS = 120;

    /**
     * Runs $create once per user and Idempotency-Key, and gives the id of what it created; without a usable key it just runs.
     *
     * @param  string  $what  the purpose: a key belongs to one
     * @param  Closure(): int  $create
     *
     * @throws Refusal `busy` when the first request with the key is still running
     */
    public static function create(Request $request, string $what, Closure $create): int
    {
        $key = (string) $request->headers->get('Idempotency-Key');
        $signedIn = app(FeedbackBoard::class)->resolveUser();

        if ($signedIn === null || preg_match('/^[\x21-\x7E]{1,200}$/D', $key) !== 1) {
            return $create();
        }

        $name = 'feedback-board:once:'.hash('sha256', implode('|', [$what, $signedIn['guard'], $signedIn['user']->getKey(), $key]));
        $cache = Cache::store(config('feedback-board.destinations.lock_store'));
        $lock = $cache->lock($name.':lock', self::LEASE_SECONDS);

        try {
            $lock->block(self::WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw Refusal::because('busy', __('feedback-board::feedback-board.agents.busy'));
        }

        try {
            $id = $cache->get($name);

            if ($id === null) {
                $id = $create();
                $cache->put($name, $id, self::REMEMBER_SECONDS);
            }

            return (int) $id;
        } finally {
            $lock->release();
        }
    }
}
