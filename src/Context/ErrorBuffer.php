<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Context;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class ErrorBuffer
{
    public const KEEP = 5;

    public const TTL = 1800; // seconds

    /** @param array<string, mixed> $error */
    public function push(Model $user, array $error): void
    {
        $key = $this->key($user);
        $kept = $this->since($this->cache()->get($key), now()->subSeconds(self::TTL));

        // No lock: two errors written at the same instant may lose one.
        $this->cache()->put($key, array_slice([$error, ...$kept], 0, self::KEEP), self::TTL);
    }

    /** @return list<array<string, mixed>> newest first */
    public function recent(Model $user, int $minutes, int $max): array
    {
        $since = now()->subSeconds(min($minutes * 60, self::TTL));

        return array_slice($this->since($this->cache()->get($this->key($user)), $since), 0, max(0, $max));
    }

    /** @return list<array<string, mixed>> */
    private function since(mixed $stored, Carbon $since): array
    {
        if (! is_array($stored) || ! array_is_list($stored)) {
            return [];
        }

        $kept = [];

        foreach ($stored as $error) {
            $at = is_array($error) ? $this->time($error['at'] ?? null) : null;

            if ($at !== null && $at->gte($since)) {
                $kept[] = $error;
            }
        }

        return $kept;
    }

    private function time(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function key(Model $user): string
    {
        return 'feedback-board:errors:'.sha1($user->getMorphClass().'|'.$user->getKey());
    }

    private function cache(): Repository
    {
        return Cache::store(config('feedback-board.context.errors.store'));
    }
}
