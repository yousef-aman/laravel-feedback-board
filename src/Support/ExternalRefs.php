<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

final class ExternalRefs
{
    /** @throws LockTimeoutException */
    public static function put(int $itemId, string $key, mixed $value): void
    {
        $store = config('feedback-board.destinations.lock_store');

        Cache::store($store)->lock('feedback-board:github:'.$itemId, 10)->block(8, function () use ($itemId, $key, $value) {
            $fresh = FeedbackItem::find($itemId);
            if ($fresh === null) {
                return;
            }
            $fresh->forceFill([
                'external_refs' => array_merge($fresh->external_refs ?? [], [$key => $value]),
            ])->save();
        });
    }
}
