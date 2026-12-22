<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Closure;
use Illuminate\Support\Facades\Cache;

final class OutcomeReplyLock
{
    public static function run(int $itemId, Closure $work): mixed
    {
        return Cache::store(config('feedback-board.destinations.lock_store'))
            ->lock('feedback-board:prepared:'.$itemId, 10)
            ->block(5, $work);
    }
}
