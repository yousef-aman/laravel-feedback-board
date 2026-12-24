<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use YousefAman\FeedbackBoard\FeedbackBoard;

/** Mail is sent inside the request, so an answer can be lost after the work is done: a repeat must not do it again. */
final class Once
{
    private const REMEMBER_SECONDS = 3600;

    private const WAIT_SECONDS = 10;

    // Longer than an upload to a slow disk takes: when it ends, a waiting repeat creates a second time.
    private const LEASE_SECONDS = 120;

    /** @param  class-string<Model>  $model */
    private function __construct(private readonly Repository $cache, private readonly string $name, private readonly string $model) {}

    /**
     * Runs $create once per user and Idempotency-Key, and gives what it made; without a usable key it just runs.
     *
     * @template T of Model
     *
     * @param  string  $what  the purpose: a key belongs to one
     * @param  class-string<T>  $model
     * @param  Closure(Closure(T): T): T  $create  hands what it made to the closure it is given, inside its transaction: the mails leave after that
     * @return T
     *
     * @throws Refusal `busy` when the first request with the key is still running
     */
    public static function create(Request $request, string $what, string $model, Closure $create): Model
    {
        $key = (string) $request->headers->get('Idempotency-Key');
        $signedIn = app(FeedbackBoard::class)->resolveUser();

        if ($signedIn === null || preg_match('/^[\x21-\x7E]{1,200}$/D', $key) !== 1) {
            return $create(fn (Model $made): Model => $made);
        }

        $name = 'feedback-board:once:'.hash('sha256', implode('|', [$what, $signedIn['guard'], $signedIn['user']->getKey(), $key]));
        $once = new self(Cache::store(config('feedback-board.destinations.lock_store')), $name, $model);

        return $once->made() ?? $once->alone(fn (): Model => $once->made() ?? $once->make($create));
    }

    /** What the first request made; null for a row that is gone or was never committed, too. */
    private function made(): ?Model
    {
        $id = $this->cache->get($this->name);

        return $id === null ? null : $this->model::onWriteConnection()->find($id);
    }

    private function make(Closure $create): Model
    {
        try {
            return $create(function (Model $made): Model {
                $this->cache->put($this->name, $made->getKey(), self::REMEMBER_SECONDS);

                return $made;
            });
        } catch (\Throwable $e) {
            // Rolled back: on SQLite the next row, of anyone, gets the id that was remembered.
            rescue(fn () => $this->made() ?? $this->cache->forget($this->name), report: false);

            throw $e;
        }
    }

    private function alone(Closure $do): Model
    {
        // Without locks only repeats sent at the same moment are not recognised.
        if (! $this->cache->getStore() instanceof LockProvider) {
            return $do();
        }

        $lock = $this->cache->lock($this->name.':lock', self::LEASE_SECONDS);

        try {
            $lock->block(self::WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw Refusal::because('busy', __('feedback-board::feedback-board.agents.busy'));
        }

        try {
            return $do();
        } finally {
            $lock->release();
        }
    }
}
